<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class BackupService
{
    private const SETTINGS_FILE = 'backup-settings.json';

    private const LOCAL_DIR = 'backups';

    private const FOLDER_NAME = 'Sadad-Backups';

    private const KEEP = 14;

    private const FIRST_LINE = '-- نظام سداد / نسخة احتياطية';

    private const LAST_LINE = 'SET FOREIGN_KEY_CHECKS=1;';

    private const REFUSED = 'هذا الملف ليس نسخة احتياطية من هذا النظام، أو فيه أوامر غير مسموحة.';

    /**
     * نص محفوظ داخل علامتي '. لا يقبل من الهروب إلا '' و\\ وهما كل ما يكتبه sqlValue()، فتقرأ القاعدة حدوده
     * كما نقرؤها مهما كان sql_mode: لو قُبل \' لانتهى النص عندها في وضع NO_BACKSLASH_ESCAPES وصار ما بعده أمراً.
     */
    private const SQL_STRING = <<<'RE'
        '(?:[^'\\]++|\\\\|'')*+'
        RE;

    public function defaults(): array
    {
        return [
            'auto_enabled' => false,
            'time' => '22:00',
            'drive' => '',
            'keep' => self::KEEP,
            'last_backup_at' => null,
            'last_backup_path' => null,
            'last_backup_status' => null,
            'last_backup_size' => null,
            'last_error' => null,
            'last_used_fallback' => false,
            'last_restore_at' => null,
            'last_restore_name' => null,
        ];
    }

    public function settings(): array
    {
        $path = $this->settingsPath();
        if (! File::exists($path)) {
            return $this->defaults();
        }
        try {
            $saved = json_decode(File::get($path), true);

            return array_merge($this->defaults(), is_array($saved) ? $saved : []);
        } catch (\Throwable) {
            return $this->defaults();
        }
    }

    public function saveSettings(array $data): array
    {
        $current = $this->settings();
        $time = $data['time'] ?? $current['time'];
        if (! preg_match('/^\d{2}:\d{2}$/', (string) $time)) {
            $time = '22:00';
        }
        $merged = array_merge($current, [
            'auto_enabled' => ! empty($data['auto_enabled']),
            'time' => $time,
            'drive' => strtoupper(trim((string) ($data['drive'] ?? $current['drive']))),
            'keep' => max(3, min(60, (int) ($data['keep'] ?? $current['keep']))),
        ]);
        $this->writeSettings($merged);

        return $merged;
    }

    public function status(): array
    {
        $settings = $this->settings();
        $drives = $this->drives();
        $selected = $this->findDrive($settings['drive'], $drives);

        return [
            'settings' => $settings,
            'drives' => $drives,
            'selected_drive' => $selected,
            'flash_connected' => collect($drives)->contains(fn ($d) => $d['removable'] && $d['ready']),
            'history' => $this->history(),
            'local_path' => $this->localDir(),
        ];
    }

    public function drives(): array
    {
        $rows = $this->queryWindowsDisks();
        $list = [];
        foreach ($rows as $row) {
            $letter = strtoupper(rtrim((string) ($row['DeviceID'] ?? ''), '\\'));
            if ($letter === '') {
                continue;
            }
            $type = (int) ($row['DriveType'] ?? 0);
            $free = (int) ($row['FreeSpace'] ?? 0);
            $size = (int) ($row['Size'] ?? 0);
            $list[] = [
                'letter' => $letter,
                'label' => trim((string) ($row['VolumeName'] ?? '')) ?: $letter,
                'type' => $type,
                'removable' => $type === 2,
                'local' => $type === 3,
                'ready' => $size > 0,
                'free_bytes' => $free,
                'size_bytes' => $size,
                'free_label' => $this->formatBytes($free),
                'size_label' => $this->formatBytes($size),
            ];
        }

        usort($list, function ($a, $b) {
            if ($a['removable'] !== $b['removable']) {
                return $a['removable'] ? -1 : 1;
            }

            return strcmp($a['letter'], $b['letter']);
        });

        return $list;
    }

    public function history(): array
    {
        $files = [];
        $settings = $this->settings();
        $dirs = [$this->localDir()];
        $selected = $this->destinationDir($settings['drive'], false);
        if ($selected && $selected !== $this->localDir()) {
            $dirs[] = $selected;
        }

        foreach ($dirs as $dir) {
            if (! File::isDirectory($dir)) {
                continue;
            }
            foreach (File::files($dir) as $file) {
                if (strtolower($file->getExtension()) !== 'sql') {
                    continue;
                }
                $files[] = [
                    'name' => $file->getFilename(),
                    'path' => $file->getPathname(),
                    'size' => $this->formatBytes($file->getSize()),
                    'at' => Carbon::createFromTimestamp($file->getMTime(), 'Asia/Baghdad')->toDateTimeString(),
                    'on_flash' => $this->isOnSelectedDrive($file->getPathname(), $settings['drive']),
                ];
            }
        }

        usort($files, fn ($a, $b) => strcmp($b['at'], $a['at']));

        return array_slice($files, 0, 20);
    }

    public function run(string $mode = 'manual'): array
    {
        $settings = $this->settings();
        $sql = $this->createSqlDump();
        $name = 'sadad-'.Carbon::now('Asia/Baghdad')->format('Y-m-d-His').'.sql';

        $usedFallback = false;
        $dir = $this->destinationDir($settings['drive'], true);
        if (! $dir) {
            $dir = $this->localDir();
            $usedFallback = (bool) $settings['drive'];
            File::ensureDirectoryExists($dir);
        }

        $path = rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$name;
        File::put($path, $sql);
        $this->pruneOld($dir, (int) $settings['keep']);

        $settings['last_backup_at'] = Carbon::now('Asia/Baghdad')->toDateTimeString();
        $settings['last_backup_path'] = $path;
        $settings['last_backup_status'] = $usedFallback ? 'fallback' : 'ok';
        $settings['last_backup_size'] = $this->formatBytes(strlen($sql));
        $settings['last_error'] = $usedFallback
            ? 'الفلاش غير متصل، تم الحفظ على القرص المحلي'
            : null;
        $settings['last_used_fallback'] = $usedFallback;
        $this->writeSettings($settings);

        return [
            'path' => $path,
            'size' => $settings['last_backup_size'],
            'at' => $settings['last_backup_at'],
            'fallback' => $usedFallback,
            'mode' => $mode,
        ];
    }

    public function restoreFromSql(string $sql, string $sourceName = ''): array
    {
        $sql = $this->normalizeSql($sql);
        if (! preg_match('/\b(DROP\s+TABLE|CREATE\s+TABLE|INSERT\s+INTO)\b/i', $sql)) {
            throw new BusinessException('ملف النسخة غير صالح. اختر ملف SQL صادر من هذا النظام.');
        }

        $statements = $this->statements($sql);

        try {
            $safety = $this->run('pre-restore');
        } catch (\Throwable $e) {
            report($e);
            throw new BusinessException('تعذّر حفظ نسخة أمان من البيانات الحالية، فلم تُستعد النسخة ولم يتغير شيء. تأكد أن في القرص مساحة كافية ثم حاول مرة أخرى.');
        }

        // جملة بعد جملة: الملف كاملاً أكبر مما تقبله القاعدة في طلب واحد (max_allowed_packet، وهو 1 م.ب في XAMPP).
        $pdo = DB::connection()->getPdo();
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $pdo->exec('SET autocommit=0');
            foreach ($statements as $statement) {
                $pdo->exec($statement);
            }
            // نسخة أقدم من سجل المرتجعات أو سجل معرّفات الدفعات لا تمسّ جدوله، وسجلاته الحالية لا تطابق الفواتير المستعادة.
            foreach ($this->logsMissingFrom($sql) as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            // نص خطأ القاعدة لا يفيد من في المحل ويكشف بنيتها، فمكانه سجل الأعطال. وحذف الجداول وإنشاؤها
            // يُحفظ فوراً ولا يُلغى، فقد صارت البيانات ناقصة وعلاجها نسخة الأمان التي أُخذت قبل قليل.
            report($e);
            $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $safety['path']);
            throw new BusinessException('توقفت الاستعادة قبل أن تكتمل، فقد تكون البيانات الآن ناقصة. استعد نسخة الأمان التي حُفظت قبلها مباشرة: '.$path);
        } finally {
            rescue(function () use ($pdo) {
                $pdo->exec('ROLLBACK');
                $pdo->exec('SET autocommit=1');
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            }, report: false);
        }

        $settings = $this->settings();
        $settings['last_restore_at'] = Carbon::now('Asia/Baghdad')->toDateTimeString();
        $settings['last_restore_name'] = $sourceName;
        $settings['last_error'] = null;
        $this->writeSettings($settings);

        return [
            'at' => $settings['last_restore_at'],
            'name' => $sourceName,
        ];
    }

    public function restoreFromPath(string $path): array
    {
        $allowed = collect($this->history())->contains(fn ($item) => $item['path'] === $path);
        if (! $allowed || ! File::exists($path)) {
            throw new BusinessException('ملف النسخة غير موجود أو غير مسموح.');
        }

        return $this->restoreFromSql(File::get($path), basename($path));
    }

    public function runScheduled(): void
    {
        $settings = $this->settings();
        if (! $settings['auto_enabled']) {
            return;
        }
        $now = Carbon::now('Asia/Baghdad')->format('H:i');
        if ($now !== $settings['time']) {
            return;
        }
        if ($settings['last_backup_at']) {
            $last = Carbon::parse($settings['last_backup_at'], 'Asia/Baghdad');
            if ($last->isSameDay(Carbon::now('Asia/Baghdad')) && $last->format('H:i') === $settings['time']) {
                return;
            }
        }
        $this->run('auto');
    }

    private function settingsPath(): string
    {
        return storage_path('app/'.self::SETTINGS_FILE);
    }

    private function writeSettings(array $settings): void
    {
        File::ensureDirectoryExists(storage_path('app'));
        File::put($this->settingsPath(), json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    private function localDir(): string
    {
        $dir = storage_path('app/'.self::LOCAL_DIR);
        File::ensureDirectoryExists($dir);

        return $dir;
    }

    private function destinationDir(?string $drive, bool $create): ?string
    {
        $drive = strtoupper(trim((string) $drive));
        if ($drive === '') {
            return $create ? $this->localDir() : null;
        }
        $root = rtrim($drive, '\\/').DIRECTORY_SEPARATOR;
        if (! is_dir($root)) {
            return null;
        }
        $dir = $root.self::FOLDER_NAME;
        if ($create) {
            File::ensureDirectoryExists($dir);
        }

        return is_dir($dir) || $create ? $dir : null;
    }

    private function findDrive(string $letter, array $drives): ?array
    {
        $letter = strtoupper(rtrim($letter, '\\/'));
        foreach ($drives as $drive) {
            if ($drive['letter'] === $letter) {
                return $drive;
            }
        }

        return null;
    }

    private function isOnSelectedDrive(string $path, string $drive): bool
    {
        $drive = strtoupper(rtrim($drive, '\\/'));

        return $drive !== '' && str_starts_with(strtoupper($path), $drive);
    }

    private function pruneOld(string $dir, int $keep): void
    {
        $files = collect(File::files($dir))
            ->filter(fn ($f) => strtolower($f->getExtension()) === 'sql')
            ->sortByDesc(fn ($f) => $f->getMTime())
            ->values();
        foreach ($files->slice($keep) as $old) {
            File::delete($old->getPathname());
        }
    }

    private function createSqlDump(): string
    {
        $database = (string) config('database.connections.mysql.database');
        $now = Carbon::now('Asia/Baghdad')->toDateTimeString();
        $sql = self::FIRST_LINE."\n-- {$now}\n-- {$database}\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";

        $tables = array_map(fn ($row) => array_values((array) $row)[0], DB::select('SHOW TABLES'));
        foreach ($tables as $table) {
            $createRow = DB::select("SHOW CREATE TABLE `{$table}`")[0];
            $createSql = $createRow->{'Create Table'} ?? '';
            if ($createSql === '') {
                continue;
            }
            $sql .= "DROP TABLE IF EXISTS `{$table}`;\n{$createSql};\n\n";
            $rows = DB::table($table)->get();
            foreach ($rows as $row) {
                $data = (array) $row;
                $cols = implode('`,`', array_keys($data));
                $vals = implode(',', array_map(fn ($v) => $this->sqlValue($v), $data));
                $sql .= "INSERT INTO `{$table}` (`{$cols}`) VALUES ({$vals});\n";
            }
            $sql .= "\n";
        }

        return $sql.self::LAST_LINE."\n";
    }

    /**
     * السجلات التي لا تحويها النسخة فتُفرَّغ بعد استعادتها. معرّفات الدفعات منها: لو بقيت لدفعة ليست في النسخة
     * لأجيبت إعادة طلبها «مسجّلة من قبل» والدفعة غير موجودة.
     */
    private function logsMissingFrom(string $sql): array
    {
        return array_values(array_filter(
            ['sale_returns', 'payment_requests'],
            fn (string $table) => ! str_contains($sql, "CREATE TABLE `{$table}`"),
        ));
    }

    private function normalizeSql(string $sql): string
    {
        $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;

        return trim($sql);
    }

    /**
     * جمل الملف بالترتيب، بعد التأكد أنه كامل وأن كل جملة فيه من الأشكال التي يكتبها createSqlDump().
     * الفاصلة المنقوطة داخل نص محفوظ لا تنهي الجملة. وتُعاد كل جملة بلا التعليقات التي قبلها.
     */
    private function statements(string $sql): array
    {
        $found = preg_match_all("/\\G(?:--[^\n]*+|[^';-]++|'(?:[^'\\\\]++|\\\\.|'')*+'|-)*+;/s", $sql, $matches);
        $rest = substr($sql, strlen(implode('', $matches[0] ?? [])));
        // ملف من هذا النظام بلا سطره الأخير قُطع بين جملتين.
        $cut = str_starts_with($sql, self::FIRST_LINE) && ! str_ends_with($sql, self::LAST_LINE);
        if (! $found || $cut || trim(preg_replace('/^\s*--.*$/m', '', $rest)) !== '') {
            throw new BusinessException('ملف النسخة ناقص أو تالف.');
        }

        // قائمة سماح لا قائمة منع: الجمل تُنفَّذ بمستخدم القاعدة، وفي المحل هو root. جملة واحدة غير متوقعة،
        // مثل SELECT … INTO OUTFILE، تكتب ملف PHP في مجلد public فيُشغَّل على جهاز المحل.
        $pattern = $this->allowedStatement();
        $statements = [];
        foreach ($matches[0] as $chunk) {
            if (preg_match($pattern, $chunk, $parts) !== 1) {
                throw new BusinessException(self::REFUSED);
            }
            $statements[] = $parts['statement'];
        }

        return $statements;
    }

    /**
     * الجملة الوحيدة المقبولة في ملف الاستعادة، مسبوقة بأسطر تعليق «--» لا تُرسل إلى القاعدة: ما يكتبه createSqlDump()
     * وحده، وCREATE TABLE كما يكتبه SHOW CREATE TABLE في MariaDB وMySQL. الأسماء بين علامتي ` بلا اسم قاعدة.
     * كل ما سوى ذلك مرفوض لأنه غير موصوف هنا، لا لأنه في قائمة منع: التعليق بالنجمة، وSELECT، وUPDATE،
     * وGRANT، وCREATE USER، وLOAD DATA، وفي CREATE TABLE كل خيار يلمس ملفاً أو خادماً آخر (DATA DIRECTORY،
     * CONNECTION، UNION، ENGINE غير الأربعة)، والأعمدة المحسوبة (AS)، وPARTITION، وTABLESPACE.
     */
    private function allowedStatement(): string
    {
        static $pattern = null;
        if ($pattern !== null) {
            return $pattern;
        }

        $w = '[ \t\r\n]';
        $id = '`[A-Za-z0-9_]+`';
        $ids = "{$id}(?:{$w}*,{$w}*{$id})*";
        $str = self::SQL_STRING;
        $name = '[A-Za-z0-9_]+';
        $number = '-?[0-9]+(?:\.[0-9]+)?';
        $now = 'current_timestamp(?:\([0-9]?\))?';
        $size = "\\({$w}*[0-9]+(?:{$w}*,{$w}*[0-9]+)?{$w}*\\)";
        $jsonCheck = "CHECK{$w}*\\({$w}*json_valid{$w}*\\({$w}*{$id}{$w}*\\){$w}*\\)";

        $type = '(?:(?:tiny|small|medium|big)?int|integer|decimal|numeric|float|double|real|bit|char|varchar|binary|varbinary'
            .'|(?:tiny|medium|long)?(?:text|blob)|datetime|date|timestamp|time|year|json|uuid)'
            ."(?:{$w}*{$size})?(?:{$w}+unsigned)?(?:{$w}+zerofill)?"
            ."|(?:enum|set){$w}*\\({$w}*{$str}(?:{$w}*,{$w}*{$str})*{$w}*\\)";
        $attribute = "NOT{$w}+NULL|NULL|AUTO_INCREMENT|INVISIBLE|(?:CHARACTER{$w}+SET|CHARSET){$w}+{$name}|COLLATE{$w}+{$name}"
            ."|DEFAULT{$w}+(?:NULL|{$str}|{$number}|{$now})|ON{$w}+UPDATE{$w}+{$now}|COMMENT{$w}+{$str}|{$jsonCheck}";
        $column = "{$id}{$w}+(?:{$type})(?:{$w}+(?:{$attribute}))*";

        $part = "{$id}(?:{$w}*\\({$w}*[0-9]+{$w}*\\))?(?:{$w}+(?:ASC|DESC))?";
        $index = "(?:PRIMARY{$w}+KEY|(?:(?:UNIQUE|FULLTEXT|SPATIAL){$w}+)?KEY{$w}+{$id})(?:{$w}+USING{$w}+(?:BTREE|HASH))?"
            ."{$w}*\\({$w}*{$part}(?:{$w}*,{$w}*{$part})*{$w}*\\)(?:{$w}+(?:USING{$w}+(?:BTREE|HASH)|COMMENT{$w}+{$str}))*";
        $action = "CASCADE|SET{$w}+NULL|SET{$w}+DEFAULT|RESTRICT|NO{$w}+ACTION";
        $foreign = "CONSTRAINT{$w}+{$id}{$w}+FOREIGN{$w}+KEY{$w}*(?:{$id}{$w}*)?\\({$w}*{$ids}{$w}*\\)"
            ."{$w}*REFERENCES{$w}+{$id}{$w}*\\({$w}*{$ids}{$w}*\\)(?:{$w}+ON{$w}+(?:DELETE|UPDATE){$w}+(?:{$action}))*";
        $definition = "{$column}|{$index}|{$foreign}|CONSTRAINT{$w}+{$id}{$w}+{$jsonCheck}";
        $option = "ENGINE{$w}*={$w}*(?:InnoDB|MyISAM|Aria|MEMORY)|AUTO_INCREMENT{$w}*={$w}*[0-9]+"
            ."|(?:DEFAULT{$w}+)?(?:CHARSET|CHARACTER{$w}+SET){$w}*={$w}*{$name}|(?:DEFAULT{$w}+)?COLLATE{$w}*={$w}*{$name}"
            ."|COMMENT{$w}*={$w}*{$str}|ROW_FORMAT{$w}*={$w}*(?:DEFAULT|DYNAMIC|FIXED|COMPRESSED|REDUNDANT|COMPACT|PAGE)"
            ."|(?:PAGE_CHECKSUM|TRANSACTIONAL){$w}*={$w}*[01]";
        $create = "CREATE{$w}+TABLE{$w}+{$id}{$w}*\\({$w}*(?:{$definition})(?:{$w}*,{$w}*(?:{$definition}))*{$w}*\\)"
            ."(?:{$w}+(?:{$option}))*";

        // صف واحد كما يكتبه createSqlDump(): كل قيمة نص أو NULL، فلا دالة ولا استعلام داخل VALUES.
        $value = "(?:NULL|{$str})";
        $insert = "INSERT{$w}++INTO{$w}++{$id}{$w}*+\\({$w}*+{$ids}{$w}*+\\){$w}*+VALUES{$w}*+"
            ."\\({$w}*+{$value}(?:{$w}*+,{$w}*+{$value})*+{$w}*+\\)";

        $statement = "SET{$w}+NAMES{$w}+utf8mb4|SET{$w}+FOREIGN_KEY_CHECKS{$w}*={$w}*[01]"
            ."|DROP{$w}+TABLE{$w}+IF{$w}+EXISTS{$w}+{$id}|{$create}|{$insert}";

        return $pattern = "/\\A(?:{$w}*+--[^\\n]*+\\n)*+{$w}*+(?<statement>(?:{$statement}){$w}*+;)\\z/i";
    }

    private function sqlValue(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        return "'".str_replace(['\\', "'"], ['\\\\', "''"], (string) $value)."'";
    }

    private function queryWindowsDisks(): array
    {
        $command = 'powershell -NoProfile -ExecutionPolicy Bypass -Command "Get-CimInstance Win32_LogicalDisk | Select-Object DeviceID,DriveType,VolumeName,FreeSpace,Size | ConvertTo-Json -Compress"';
        $output = [];
        @exec($command, $output);
        $json = trim(implode('', $output));
        if ($json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            return [];
        }

        return isset($decoded['DeviceID']) ? [$decoded] : $decoded;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0';
        }
        $units = ['بايت', 'ك.ب', 'م.ب', 'ج.ب'];
        $i = (int) floor(log($bytes, 1024));
        $i = min($i, count($units) - 1);

        return round($bytes / (1024 ** $i), 1).' '.$units[$i];
    }
}
