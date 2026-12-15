<?php

use App\Services\BackupService;

// استعادة النسخة تنفّذ الملف جملةً جملة، فتقسيمه يجب ألا ينخدع بنص محفوظ في البيانات،
// ولا يقبل إلا الجمل التي يكتبها النظام نفسه: الجمل تُنفَّذ بمستخدم القاعدة، وفي المحل هو root.
function backupStatements(string $sql): array
{
    return (new ReflectionMethod(BackupService::class, 'statements'))->invoke(new BackupService, $sql);
}

function backupValue(mixed $value): string
{
    return (new ReflectionMethod(BackupService::class, 'sqlValue'))->invoke(new BackupService, $value);
}

/** ملف كما يكتبه createSqlDump(): أسطر التعليق الثلاثة، ثم الجمل، ثم السطر الأخير. */
function backupFile(array $statements): string
{
    return "-- نظام سداد / نسخة احتياطية\n-- 2026-12-15 10:00:00\n-- sales_system\n"
        ."SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n"
        .implode("\n", $statements)
        ."\n\nSET FOREIGN_KEY_CHECKS=1;";
}

const BACKUP_REFUSED = 'هذا الملف ليس نسخة احتياطية من هذا النظام، أو فيه أوامر غير مسموحة.';

it('splits a backup into its statements and loses nothing', function () {
    $values = [
        "'O''Neil; DROP TABLE x;\n-- no'",
        "'ends with a slash \\\\'",
        "'\\\\'' ; '",
        "''",
        "'سطر\r\nثانٍ; INSERT INTO `a` VALUES (''x'');'",
        "'a--b;c'",
    ];
    $statements = [
        'SET NAMES utf8mb4;',
        "CREATE TABLE `a` (\n  `name` varchar(10) DEFAULT '' COMMENT 'x;y',\n  `n` int(11) DEFAULT NULL\n) ENGINE=InnoDB;",
        ...array_map(fn ($value) => "INSERT INTO `a` (`name`,`n`) VALUES ({$value},'-1');", $values),
    ];

    expect(backupStatements("-- نسخة احتياطية; don't split here\n".implode("\n", $statements)))->toBe($statements);
});

it('accepts comments after the last statement', function () {
    expect(backupStatements("SET NAMES utf8mb4;\n-- Dump completed\n"))->toBe(['SET NAMES utf8mb4;']);
});

it('never sends the comment lines to the database', function () {
    $statements = backupStatements("-- one\n  -- two; still a comment\r\nSET NAMES utf8mb4; -- trailing\nSET FOREIGN_KEY_CHECKS=0;");

    expect($statements)->toBe(['SET NAMES utf8mb4;', 'SET FOREIGN_KEY_CHECKS=0;']);
});

it('takes a row for data whatever its values say', function () {
    $sql = "INSERT INTO `debtor_users` (`id`,`name`,`phone`) VALUES ('1','Grant; REVOKE ''x''); DROP DATABASE y; --',NULL);";

    expect(backupStatements($sql))->toBe([$sql]);
});

it('keeps every value the system writes, byte for byte', function () {
    $values = [
        'محمد عبد الحسين «الكاظمي»',
        "O'Neil ''double'' \"dq\" `bt`",
        'C:\\path\\to\\file \\\\ ends with a slash\\',
        "a backslash before a quote \\' ; more",
        "x'); SELECT '<?php system(\$_GET[c]); ?>' INTO OUTFILE 'C:/xampp/htdocs/p.php'; -- ",
        "/* c */ # hash -- dash /*!50000 GRANT ALL ON *.* TO x */ LOAD_FILE('/etc/passwd')",
        "سطر\r\nثاني\n\tثالث",
        "nul\0byte",
        'emoji 👟 تم',
        '',
        null,
        12.5,
        -3,
        str_repeat("نص طويل 'x' \\y\\ ; -- ", 20000),
        str_repeat("''\\\\", 50000),
    ];
    $statements = array_map(
        fn ($value) => 'INSERT INTO `debtor_users` (`id`,`name`,`city`) VALUES (\'1\','.backupValue($value).',NULL);',
        $values,
    );

    expect(backupStatements(backupFile($statements)))->toBe(['SET NAMES utf8mb4;', 'SET FOREIGN_KEY_CHECKS=0;', ...$statements, 'SET FOREIGN_KEY_CHECKS=1;']);
});

// كما كتبها SHOW CREATE TABLE في MariaDB 10.4 (XAMPP) لجداول المشروع ولجداول تجربة فيها كل خيار مقبول.
const MARIADB_TABLES = [
    "CREATE TABLE `items` (\n  `id` char(36) NOT NULL,\n  `user_id` char(36) NOT NULL,\n  `size` varchar(255) NOT NULL,\n  `quantity` int(11) NOT NULL,\n  `status` enum('available','sold_out') NOT NULL DEFAULT 'available',\n  `created_at` timestamp NULL DEFAULT NULL,\n  `index_count` int(11) DEFAULT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
    "CREATE TABLE `migrations` (\n  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,\n  `migration` varchar(255) NOT NULL,\n  `batch` int(11) NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB AUTO_INCREMENT=27 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
    "CREATE TABLE `sale_items` (\n  `id` char(36) NOT NULL,\n  `sale_id` char(36) NOT NULL,\n  `price` decimal(10,2) NOT NULL,\n  `returned_quantity` int(11) NOT NULL DEFAULT 0,\n  `quantity` int(11) NOT NULL,\n  PRIMARY KEY (`id`),\n  KEY `sale_items_sale_id_index` (`sale_id`),\n  KEY `sale_items_report_index` (`sale_id`,`returned_quantity`,`quantity`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
    "CREATE TABLE `sessions` (\n  `id` varchar(255) NOT NULL,\n  `user_id` bigint(20) unsigned DEFAULT NULL,\n  `user_agent` text DEFAULT NULL,\n  `payload` longtext NOT NULL,\n  `last_activity` int(11) NOT NULL,\n  PRIMARY KEY (`id`),\n  KEY `sessions_user_id_index` (`user_id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
    "CREATE TABLE `cache_locks` (\n  `key` varchar(255) NOT NULL,\n  `owner` varchar(255) NOT NULL,\n  `expiration` int(11) NOT NULL,\n  PRIMARY KEY (`key`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
    "CREATE TABLE `zz_types` (\n  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `j` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`j`)),\n  `e` enum('a''b','c\\\\d','x;y') NOT NULL DEFAULT 'a''b',\n  `st` set('r','g') DEFAULT NULL,\n  `d` double NOT NULL DEFAULT -1.5,\n  `f` float(8,2) unsigned zerofill DEFAULT NULL,\n  `dt` datetime(6) DEFAULT NULL,\n  `ts` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),\n  `y` year(4) DEFAULT NULL,\n  `t` time DEFAULT NULL,\n  `b` blob DEFAULT NULL,\n  `vb` varbinary(16) DEFAULT NULL,\n  `bn` binary(4) DEFAULT NULL,\n  `latin` varchar(20) CHARACTER SET latin1 COLLATE latin1_swedish_ci DEFAULT 'x' COMMENT 'it''s \\\\ ; -- /* c */',\n  `bincol` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',\n  `hidden` int(11) INVISIBLE DEFAULT 7,\n  `body` text DEFAULT NULL,\n  PRIMARY KEY (`id`),\n  UNIQUE KEY `zz_u` (`e`,`latin`),\n  KEY `zz_prefix` (`body`(100)) COMMENT 'idx ''c''',\n  KEY `zz_hash` (`d`) USING HASH,\n  FULLTEXT KEY `zz_ft` (`body`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC COMMENT='tbl ''comment'' ; \\\\';",
    "CREATE TABLE `zz_child` (\n  `id` int(11) NOT NULL,\n  `parent_id` int(11) DEFAULT NULL,\n  KEY `zz_fk` (`parent_id`),\n  CONSTRAINT `zz_fk` FOREIGN KEY (`parent_id`) REFERENCES `zz_parent` (`id`) ON DELETE CASCADE ON UPDATE SET NULL,\n  CONSTRAINT `zz_chk` CHECK (json_valid(`id`))\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
    "CREATE TABLE `zz_aria` (\n  `id` int(11) NOT NULL,\n  `v` varchar(10) DEFAULT NULL\n) ENGINE=Aria DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci PAGE_CHECKSUM=1;",
    "CREATE TABLE `zz_myisam` (\n  `id` int(11) NOT NULL AUTO_INCREMENT,\n  PRIMARY KEY (`id`)\n) ENGINE=MyISAM AUTO_INCREMENT=50 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
    "CREATE TABLE `zz_memory` (\n  `id` int(11) NOT NULL\n) ENGINE=MEMORY DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
];

// كما يكتبها SHOW CREATE TABLE في MySQL 8: أعداد بلا عرض، وCURRENT_TIMESTAMP، وjson، وترتيب تنازلي في الفهرس.
const MYSQL_TABLES = [
    "CREATE TABLE `users` (\n  `id` bigint unsigned NOT NULL AUTO_INCREMENT,\n  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,\n  `email` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,\n  `meta` json DEFAULT NULL,\n  `score` decimal(10,2) NOT NULL DEFAULT '0.00',\n  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n  PRIMARY KEY (`id`) USING BTREE,\n  UNIQUE KEY `users_email_unique` (`email`),\n  KEY `users_name_created_at_index` (`name`,`created_at` DESC)\n) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
    "CREATE TABLE `orders` (\n  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,\n  `user_id` bigint unsigned NOT NULL,\n  PRIMARY KEY (`id`),\n  KEY `orders_user_id_foreign` (`user_id`),\n  CONSTRAINT `orders_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE NO ACTION\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;",
];

it('accepts a whole backup of this system', function (array $tables, string $eol) {
    $statements = [];
    foreach ($tables as $create) {
        preg_match('/^CREATE TABLE (`\w+`)/', $create, $name);
        $statements[] = "DROP TABLE IF EXISTS {$name[1]};";
        $statements[] = $create;
        $statements[] = "INSERT INTO {$name[1]} (`id`,`name`) VALUES ('1',".backupValue("Ali's \\ ; shop").');';
        $statements[] = "INSERT INTO {$name[1]} (`id`,`name`) VALUES ('2',NULL);";
    }
    $file = str_replace("\n", $eol, backupFile($statements));
    $expected = array_map(fn ($statement) => str_replace("\n", $eol, $statement), $statements);

    expect(backupStatements($file))->toBe(['SET NAMES utf8mb4;', 'SET FOREIGN_KEY_CHECKS=0;', ...$expected, 'SET FOREIGN_KEY_CHECKS=1;']);
})->with([
    'MariaDB' => [MARIADB_TABLES],
    'MySQL 8' => [MYSQL_TABLES],
])->with([
    'LF' => "\n",
    'CRLF, as saved by Notepad' => "\r\n",
]);

it('accepts several statements on one line and keywords in any case', function () {
    expect(backupStatements('SET NAMES utf8mb4; set foreign_key_checks = 0; drop table if exists `a`; insert into `a` (`n`) values (null);'))
        ->toBe(['SET NAMES utf8mb4;', 'set foreign_key_checks = 0;', 'drop table if exists `a`;', 'insert into `a` (`n`) values (null);']);
});

it('refuses any statement a backup of this system never has', function (string $sql) {
    expect(fn () => backupStatements("SET NAMES utf8mb4;\n{$sql}"))->toThrow(RuntimeException::class, BACKUP_REFUSED);
})->with([
    // ما جرّبه فحص الأمان على النسخة السابقة فقبلته
    'write a PHP file' => "SELECT '<?php system(\$_GET[\"c\"]); ?>' INTO OUTFILE 'C:/xampp/htdocs/sales-system-backend/public/p.php';",
    'write a binary file' => "SELECT 0x3c3f706870206563686f20313b203f3e INTO DUMPFILE 'C:/xampp/htdocs/sales-system-backend/public/p.php';",
    'create a database user' => "CREATE USER 'x'@'%' IDENTIFIED BY 'p';",
    'read .env into a table' => "LOAD DATA INFILE 'C:/xampp/htdocs/sales-system-backend/.env' INTO TABLE `debtor_users` FIELDS TERMINATED BY '\\n';",
    'change passwords' => "UPDATE `users` SET `password` = '\$2y\$10\$x';",
    'drop the database behind a comment' => 'DROP/**/DATABASE `sales_system`;',
    // الكتابة بأشكال أخرى
    'mixed case and extra spaces' => "sElEcT   'x'\n\tInTo    OutFile 'p.php';",
    'executable comment' => "/*!50000 SELECT 'x' INTO OUTFILE 'p.php' */;",
    'executable comment inside an allowed statement' => 'SET NAMES utf8mb4 /*!50000 , @a := (SELECT 1) */;',
    'comment inside a create' => 'CREATE TABLE `t` (`id` int(11) NOT NULL) /* x */ ENGINE=InnoDB;',
    'hash comment hiding a statement' => "INSERT INTO `a` (`n`) VALUES ('x') # ' \n; GRANT ALL ON *.* TO x; # ';",
    'a name hiding a statement' => "INSERT INTO `a'` (`n`) VALUES (1); REVOKE ALL ON *.* FROM x; -- ';",
    'second statement on the same line' => "INSERT INTO `a` (`n`) VALUES ('x'); SELECT 'x' INTO OUTFILE 'p.php';",
    'backslash-escaped quote' => "INSERT INTO `a` (`n`) VALUES ('x\\'); SELECT 1 INTO OUTFILE 'p.php'; -- ');",
    // INSERT غير الذي يكتبه النظام
    'function in values' => "INSERT INTO `a` (`n`) VALUES (LOAD_FILE('/etc/passwd'));",
    'subquery in values' => 'INSERT INTO `a` (`n`) VALUES ((SELECT `password` FROM `users` LIMIT 1));',
    'hex in values' => 'INSERT INTO `a` (`n`) VALUES (0x41);',
    'joined strings' => "INSERT INTO `a` (`n`) VALUES ('x' 'y');",
    'insert from a select' => 'INSERT INTO `a` (`n`) SELECT `password` FROM `users`;',
    'another database' => "INSERT INTO `mysql`.`user` (`n`) VALUES ('x');",
    'dot inside the name' => "INSERT INTO `mysql.user` (`n`) VALUES ('x');",
    'name without backticks' => "INSERT INTO users (`n`) VALUES ('x');",
    // SET غير الذي يكتبه النظام
    'sql mode' => "SET sql_mode='NO_BACKSLASH_ESCAPES';",
    'another character set' => 'SET NAMES gbk;',
    'global variable' => "SET GLOBAL general_log_file = 'C:/xampp/htdocs/p.php';",
    'password' => "SET PASSWORD FOR 'root'@'localhost' = PASSWORD('x');",
    // CREATE TABLE بما يلمس ملفاً أو خادماً أو ينفّذ استعلاماً
    'create from a select' => 'CREATE TABLE `t` SELECT * FROM `users`;',
    'create then select' => 'CREATE TABLE `t` (`id` int(11)) ENGINE=InnoDB AS SELECT 1;',
    'create like' => 'CREATE TABLE `t` LIKE `users`;',
    'create in another database' => 'CREATE TABLE `mysql`.`t` (`id` int(11) NOT NULL) ENGINE=InnoDB;',
    'temporary table' => 'CREATE TEMPORARY TABLE `t` (`id` int(11) NOT NULL) ENGINE=InnoDB;',
    'data directory' => "CREATE TABLE `t` (`id` int(11) NOT NULL) ENGINE=MyISAM DATA DIRECTORY='C:/xampp/htdocs';",
    'index directory' => "CREATE TABLE `t` (`id` int(11) NOT NULL) ENGINE=MyISAM INDEX DIRECTORY='C:/xampp/htdocs';",
    'remote server' => "CREATE TABLE `t` (`id` int(11) NOT NULL) ENGINE=FEDERATED CONNECTION='mysql://root@evil:3306/db/t';",
    'file engine' => "CREATE TABLE `t` (`id` int(11) NOT NULL) ENGINE=CONNECT TABLE_TYPE=CSV FILE_NAME='C:/xampp/htdocs/p.php';",
    'csv engine' => 'CREATE TABLE `t` (`id` int(11) NOT NULL) ENGINE=CSV;',
    'merge of other tables' => 'CREATE TABLE `t` (`id` int(11) NOT NULL) ENGINE=MRG_MyISAM UNION=(`users`);',
    'partitions' => 'CREATE TABLE `t` (`id` int(11) NOT NULL) ENGINE=InnoDB PARTITION BY HASH (`id`) PARTITIONS 2;',
    'tablespace' => 'CREATE TABLE `t` (`id` int(11) NOT NULL) TABLESPACE `x` ENGINE=InnoDB;',
    'encryption' => 'CREATE TABLE `t` (`id` int(11) NOT NULL) ENGINE=InnoDB ENCRYPTED=YES ENCRYPTION_KEY_ID=2;',
    'generated column' => 'CREATE TABLE `t` (`id` int(11) NOT NULL, `g` int(11) GENERATED ALWAYS AS (`id` + 1) VIRTUAL) ENGINE=InnoDB;',
    'expression default' => "CREATE TABLE `t` (`id` varchar(10) DEFAULT (load_file('x'))) ENGINE=InnoDB;",
    'check other than json' => 'CREATE TABLE `t` (`id` int(11) NOT NULL, CONSTRAINT `c` CHECK (`id` > (SELECT 1))) ENGINE=InnoDB;',
    'reference to another database' => 'CREATE TABLE `t` (`id` int(11) NOT NULL, CONSTRAINT `f` FOREIGN KEY (`id`) REFERENCES `mysql`.`user` (`id`)) ENGINE=InnoDB;',
    // أوامر أخرى
    'grant' => "GRANT ALL ON *.* TO 'x'@'%';",
    'create database' => 'create  database x;',
    'drop database' => 'DROP DATABASE `sales_system`;',
    'select' => 'SELECT 1;',
    'use another database' => 'USE `mysql`;',
    'trigger' => "CREATE TRIGGER `t` BEFORE INSERT ON `users` FOR EACH ROW SET NEW.`password` = 'x';",
    'alter' => 'ALTER TABLE `users` ADD `x` int(11);',
    'rename' => 'RENAME TABLE `users` TO `x`;',
    'plugin' => "INSTALL SONAME 'ha_connect';",
    'procedure call' => 'CALL `p`();',
    'sleep' => 'DO SLEEP(100);',
    'prepared statement' => "PREPARE s FROM 'SELECT 1';",
]);

it('refuses a file that was cut short', function (string $sql) {
    expect(fn () => backupStatements($sql))->toThrow(RuntimeException::class, 'ملف النسخة ناقص أو تالف.');
})->with([
    'inside a value' => "SET NAMES utf8mb4;\nINSERT INTO `a` VALUES ('half",
    'inside a statement' => "SET NAMES utf8mb4;\nINSERT INTO `a` VALUES ('x'",
    'no statement' => 'INSERT INTO',
    'between two statements' => "-- نظام سداد / نسخة احتياطية\nSET NAMES utf8mb4;\nINSERT INTO `a` (`n`) VALUES ('x');",
]);

// سجل لا تحويه النسخة لا يخص فواتيرها، فيُفرَّغ بعد الاستعادة: معرّفات الدفعات الباقية تجعل إعادة دفعة
// غير موجودة في النسخة تُجاب «مسجّلة من قبل».
it('empties the logs a restored backup does not have', function (string $tables, array $emptied) {
    $sql = implode("\n", array_map(
        fn ($table) => "DROP TABLE IF EXISTS `{$table}`;\nCREATE TABLE `{$table}` (\n  `id` char(36) NOT NULL\n);",
        array_filter(explode(',', $tables)),
    ));

    expect((new ReflectionMethod(BackupService::class, 'logsMissingFrom'))->invoke(new BackupService, $sql))->toBe($emptied);
})->with([
    'older than both logs' => ['sales,payment_dates', ['sale_returns', 'payment_requests']],
    'older than the payment ids' => ['sales,sale_returns', ['payment_requests']],
    'with both logs' => ['sales,sale_returns,payment_requests', []],
]);

it('accepts the shortest whole backup of this system', function () {
    expect(backupStatements("-- نظام سداد / نسخة احتياطية\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=1;"))->toHaveCount(2);
});
