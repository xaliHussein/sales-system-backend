<?php

use App\Exceptions\BusinessException;
use App\Services\BackupService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Tests\Support\Shop;

// الاستعادة تنفّذ جمل الملف بمستخدم القاعدة. ملف مصنوع يجب أن يُرفض قبل أي كتابة، ونص خطأ القاعدة لا يصل الواجهة.

beforeEach(function () {
    Shop::signIn();
    // نسخة الأمان وملف الإعدادات يُكتبان في storage، فلا تمسّ الاختبارات مجلد المحل ولو أخطأ الكود.
    $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sadad-backup-test-'.uniqid();
    File::ensureDirectoryExists($this->storage.DIRECTORY_SEPARATOR.'app');
    $this->app->useStoragePath($this->storage);
});

afterEach(function () {
    File::deleteDirectory($this->storage);
});

function uploadBackup(string $sql)
{
    return test()->post('/api/backup/restore', [
        'file' => UploadedFile::fake()->createWithContent('sadad-2026-12-15-100000.sql', $sql),
    ], ['Accept' => 'application/json']);
}

it('refuses a crafted backup before taking a safety copy or running anything', function (string $sql) {
    $backup = Mockery::mock(BackupService::class)->makePartial();
    $backup->shouldNotReceive('run');
    $this->app->instance(BackupService::class, $backup);

    uploadBackup("-- نظام سداد / نسخة احتياطية\nSET NAMES utf8mb4;\nDROP TABLE IF EXISTS `users`;\n{$sql}\nSET FOREIGN_KEY_CHECKS=1;\n")
        ->assertStatus(400)
        ->assertExactJson([
            'code' => 400,
            'message' => 'فشل استعادة النسخة: هذا الملف ليس نسخة احتياطية من هذا النظام، أو فيه أوامر غير مسموحة.',
            'errors' => [],
            'result' => [],
            'token' => null,
            'count' => -1,
        ]);

    expect(File::allFiles($this->storage))->toBeEmpty();
})->with([
    'php file in public' => "SELECT '<?php system(\$_GET[\"c\"]); ?>' INTO OUTFILE 'C:/xampp/htdocs/sales-system-backend/public/p.php';",
    'binary file' => "SELECT 0x3c3f70687020 INTO DUMPFILE 'C:/xampp/htdocs/sales-system-backend/public/p.php';",
    'database user' => "CREATE USER 'x'@'%' IDENTIFIED BY 'p';",
    'read .env' => "LOAD DATA INFILE 'C:/xampp/htdocs/sales-system-backend/.env' INTO TABLE `users`;",
    'new password' => "UPDATE `users` SET `password` = 'x';",
    'drop the database' => 'DROP/**/DATABASE `sales_system`;',
    'table in a folder' => "CREATE TABLE `t` (`id` int(11) NOT NULL) ENGINE=MyISAM DATA DIRECTORY='C:/xampp/htdocs';",
]);

it('says a cut file is cut, without touching anything', function () {
    $backup = Mockery::mock(BackupService::class)->makePartial();
    $backup->shouldNotReceive('run');
    $this->app->instance(BackupService::class, $backup);

    uploadBackup("-- نظام سداد / نسخة احتياطية\nSET NAMES utf8mb4;\nINSERT INTO `users` (`id`) VALUES ('1');\n")
        ->assertStatus(400)
        ->assertJsonPath('message', 'فشل استعادة النسخة: ملف النسخة ناقص أو تالف.');
});

it('keeps database errors out of the answer and writes them to the log', function () {
    Exceptions::fake();
    $this->mock(BackupService::class)->shouldReceive('restoreFromSql')
        ->andThrow(new PDOException("SQLSTATE[HY000]: General error: 1290 The MariaDB server is running with the --secure-file-priv option so it cannot execute this statement at 'C:\\xampp\\htdocs'"));

    $response = uploadBackup("SET NAMES utf8mb4;\nINSERT INTO `users` (`id`) VALUES ('1');\n")
        ->assertStatus(400)
        ->assertJsonPath('message', 'فشل استعادة النسخة بسبب عطل في الخادم. حاول مرة أخرى، وإن تكرر فأبلغ المسؤول عن النظام.');

    expect($response->getContent())->not->toContain('SQLSTATE')->not->toContain('xampp');
    Exceptions::assertReported(PDOException::class);
});

it('keeps file and database errors out of a failed backup too', function () {
    Exceptions::fake();
    $this->mock(BackupService::class)->shouldReceive('run')
        ->andThrow(new ErrorException('file_put_contents(E:\\Sadad-Backups\\sadad.sql): Failed to open stream: Permission denied'));

    $response = $this->postJson('/api/backup/run')
        ->assertStatus(400)
        ->assertJsonPath('message', 'فشل النسخ الاحتياطي. تأكد أن في القرص أو الفلاش مساحة كافية ثم حاول مرة أخرى، وإن تكرر فأبلغ المسؤول عن النظام.');

    expect($response->getContent())->not->toContain('Sadad-Backups');
    Exceptions::assertReported(ErrorException::class);
});

it('passes a refusal the user can act on as it is, without logging it', function () {
    Exceptions::fake();
    $this->mock(BackupService::class)->shouldReceive('restoreFromSql')
        ->andThrow(new BusinessException('ملف النسخة غير صالح. اختر ملف SQL صادر من هذا النظام.'));

    uploadBackup('hello;')
        ->assertStatus(400)
        ->assertJsonPath('message', 'فشل استعادة النسخة: ملف النسخة غير صالح. اختر ملف SQL صادر من هذا النظام.');

    Exceptions::assertNothingReported();
});

// حلقة التنفيذ نفسها، بقاعدة وهمية: تجربتها على MariaDB في docs/modules/backup.md.
it('sends only the accepted statements, and on a database error names the safety copy', function () {
    Exceptions::fake();
    $backup = Mockery::mock(BackupService::class)->makePartial();
    $backup->shouldReceive('run')->once()->with('pre-restore')
        ->andReturn(['path' => 'E:/Sadad-Backups/sadad-2026-12-15-095959.sql']);

    $sent = [];
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('exec')->andReturnUsing(function (string $sql) use (&$sent) {
        $sent[] = $sql;
        if (str_contains($sql, "'2'")) {
            throw new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '2' for key 'PRIMARY'");
        }

        return 0;
    });
    $connection = DB::connection();
    $real = $connection->getPdo();
    $level = $connection->transactionLevel();
    $connection->setPdo($pdo);

    $file = "-- نظام سداد / نسخة احتياطية\n-- 2026-12-15 10:00:00\n-- sales_system\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n"
        ."DROP TABLE IF EXISTS `sale_returns`;\nCREATE TABLE `sale_returns` (\n  `id` char(36) NOT NULL\n) ENGINE=InnoDB;\n"
        ."DROP TABLE IF EXISTS `payment_requests`;\nCREATE TABLE `payment_requests` (\n  `id` char(36) NOT NULL\n) ENGINE=InnoDB;\n"
        ."INSERT INTO `payment_requests` (`id`) VALUES ('1'); -- one\nINSERT INTO `payment_requests` (`id`) VALUES ('2');\n"
        ."INSERT INTO `payment_requests` (`id`) VALUES ('3');\n\nSET FOREIGN_KEY_CHECKS=1;\n";

    try {
        expect(fn () => $backup->restoreFromSql($file, 'x.sql'))->toThrow(
            BusinessException::class,
            'توقفت الاستعادة قبل أن تكتمل، فقد تكون البيانات الآن ناقصة. استعد نسخة الأمان التي حُفظت قبلها مباشرة: '
                .str_replace('/', DIRECTORY_SEPARATOR, 'E:/Sadad-Backups/sadad-2026-12-15-095959.sql'),
        );
    } finally {
        // setPdo() يصفّر عدّاد المعاملات، ومعاملة RefreshDatabase ما زالت مفتوحة على الاتصال الحقيقي.
        $connection->setPdo($real);
        (fn () => $this->transactions = $level)->call($connection);
    }

    expect($sent)->toBe([
        'SET FOREIGN_KEY_CHECKS=0',
        'SET autocommit=0',
        'SET NAMES utf8mb4;',
        'SET FOREIGN_KEY_CHECKS=0;',
        'DROP TABLE IF EXISTS `sale_returns`;',
        "CREATE TABLE `sale_returns` (\n  `id` char(36) NOT NULL\n) ENGINE=InnoDB;",
        'DROP TABLE IF EXISTS `payment_requests`;',
        "CREATE TABLE `payment_requests` (\n  `id` char(36) NOT NULL\n) ENGINE=InnoDB;",
        "INSERT INTO `payment_requests` (`id`) VALUES ('1');",
        "INSERT INTO `payment_requests` (`id`) VALUES ('2');",
        'ROLLBACK',
        'SET autocommit=1',
        'SET FOREIGN_KEY_CHECKS=1',
    ]);
    Exceptions::assertReported(PDOException::class);
    expect(File::exists($this->storage.'/app/backup-settings.json'))->toBeFalse();
});
