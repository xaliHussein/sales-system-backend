<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class BackupService
{
    private const SETTINGS_FILE = 'backup-settings.json';
    private const LOCAL_DIR = 'backups';
    private const FOLDER_NAME = 'Sadad-Backups';
    private const KEEP = 14;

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
        if (!File::exists($path)) {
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
        if (!preg_match('/^\d{2}:\d{2}$/', (string) $time)) {
            $time = '22:00';
        }
        $merged = array_merge($current, [
            'auto_enabled' => !empty($data['auto_enabled']),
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
            if (!File::isDirectory($dir)) {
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
        if (!$dir) {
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
        if (!preg_match('/\b(DROP\s+TABLE|CREATE\s+TABLE|INSERT\s+INTO)\b/i', $sql)) {
            throw new \RuntimeException('ملف النسخة غير صالح. اختر ملف SQL صادر من هذا النظام.');
        }
        if (preg_match('/\b(DROP\s+DATABASE|CREATE\s+DATABASE|GRANT|REVOKE|LOAD_FILE)\b/i', $sql)) {
            throw new \RuntimeException('ملف النسخة يحتوي أوامر غير مسموحة.');
        }

        $this->run('pre-restore');

        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(\PDO::MYSQL_ATTR_MULTI_STATEMENTS, true);
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $pdo->exec($sql);
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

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
        if (!$allowed || !File::exists($path)) {
            throw new \RuntimeException('ملف النسخة غير موجود أو غير مسموح.');
        }
        return $this->restoreFromSql(File::get($path), basename($path));
    }

    public function runScheduled(): void
    {
        $settings = $this->settings();
        if (!$settings['auto_enabled']) {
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
        if (!is_dir($root)) {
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
        $sql = "-- نظام سداد / نسخة احتياطية\n-- {$now}\n-- {$database}\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";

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

        return $sql."SET FOREIGN_KEY_CHECKS=1;\n";
    }

    private function normalizeSql(string $sql): string
    {
        $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql) ?? $sql;
        return trim($sql);
    }

    private function sqlValue(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        return "'".str_replace(["\\", "'"], ["\\\\", "''"], (string) $value)."'";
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
        if (!is_array($decoded)) {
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
