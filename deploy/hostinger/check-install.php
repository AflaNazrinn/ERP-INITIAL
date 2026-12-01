<?php
declare(strict_types=1);

/*
 * Install check for Hostinger. Upload to public_html/api/check-install.php, open
 * https://<your-domain>/api/check-install.php, read the result, then DELETE the file.
 * It only reads: PHP version and extensions, the backend files the API loads, companyconfig.php (the
 * server login, and each company's own database), the tables and columns of each company's database, and
 * what Create a Company needs, step by step, with the reason it would fail. Passwords are never printed.
 */

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
ini_set('display_errors', '0');

$ok = static fn (string $what) => print("OK    $what\n");
$bad = static fn (string $what) => print("FAIL  $what\n");
$root = dirname(__DIR__, 2);   // public_html/api → the domain folder

echo "Growth Engine install check\n\n";

// 1. PHP
version_compare(PHP_VERSION, '8.2.0', '>=') ? $ok('PHP ' . PHP_VERSION) : $bad('PHP ' . PHP_VERSION . ' (8.2 or newer needed: hPanel > Advanced > PHP Configuration)');
foreach (['pdo_mysql', 'mbstring'] as $ext) {
    extension_loaded($ext) ? $ok("extension $ext") : $bad("extension $ext is not enabled");
}

// 2. Files next to public_html, and that they are today's versions
$files = [
    'config.php' => null, 'db.php' => 'active_company', 'src/company_registry.php' => 'function use_company',
    'src/company_setup.php' => 'function company_create', 'src/migrations.php' => 'function run_migrations',
    'src/api_bootstrap.php' => 'function serve_master', 'src/master_validation.php' => 'function phone_problem',
    'src/party_records.php' => 'function party_rows_save', 'src/document_storage.php' => 'function post_list',
    'src/party_documents.php' => "'docType'", 'src/brands.php' => 'function brand_save', 'src/uoms.php' => 'function uom_save',
    'src/categories.php' => 'function category_save', 'src/warehouses.php' => 'function warehouse_save',
    'src/items.php' => 'function item_save', 'src/suppliers.php' => 'function supplier_save', 'src/customers.php' => 'function customer_save',
];
foreach ($files as $file => $marker) {
    $path = "$root/$file";
    if (!is_file($path)) {
        $bad("$file is missing (expected at " . basename($root) . "/$file, next to public_html)");
    } elseif ($marker !== null && !str_contains((string) file_get_contents($path), $marker)) {
        $bad("$file is an old version: upload today's copy");
    } else {
        $ok($file);
    }
}

// 3. The backend files load without errors
try {
    require_once "$root/src/master_validation.php";
    $ok('backend files load');
} catch (Throwable $e) {
    $bad('backend files do not load: ' . get_class($e) . ' in ' . basename($e->getFile()) . ' line ' . $e->getLine() . ': ' . $e->getMessage());
    exit;
}

// 4. companyconfig.php: the server login, and every company's own database
if (!is_file("$root/companyconfig.php")) {           // company_config() would write a new one: this page only reads
    $bad('companyconfig.php is missing next to config.php. Put your own copy back: do not start from the example, or the companies are lost');
    exit;
}
try {
    $config = company_config();
    $ok('companyconfig.php (' . count($config['companies']) . ' companies)');
} catch (Throwable $e) {
    $bad('companyconfig.php: ' . $e->getMessage());
    exit;
}
if ($config['server']['user'] === '') {
    $bad("companyconfig.php: 'server' has no user yet: fill in the MySQL login that creates company databases");
} else {
    try {
        db_connect($config['server'])->query('SELECT 1');
        $ok('server login (' . $config['server']['user'] . ')');
    } catch (Throwable $e) {
        $code = $e instanceof PDOException ? ($e->errorInfo[1] ?? $e->getCode()) : get_class($e);
        $bad("server login: error $code (check user, pass and host under 'server' in companyconfig.php)");
    }
}
print('NOTE  ' . count($config['spare_databases']) . " spare database(s) left for new companies (needed only where the server login may not CREATE DATABASE)\n");
print('NOTE  Create a Company page is ' . ($config['creation']['enabled'] ? 'on' : 'off') . ($config['creation']['key'] !== '' ? ', with an access key' : ', without an access key') . "\n");

$companies = array_keys($config['companies']);
if (!$companies) {
    print("NOTE  no companies yet: open https://<your-domain>/company.html to create the first one\n");
}
foreach ($companies as $companyCode) {
    echo "\nCompany $companyCode\n";
    try {
        use_company((string) $companyCode);
        db()->query('SELECT 1');
        $ok('database connection (' . active_company()['database']['name'] . ')');
    } catch (Throwable $e) {
        $code = $e instanceof PDOException ? ($e->errorInfo[1] ?? $e->getCode()) : get_class($e);
        $bad('database connection: ' . match ($code) {
            1045 => "access denied: check this company's user and pass in companyconfig.php",
            1049 => "unknown database: check this company's database name in companyconfig.php",
            2002 => 'cannot reach the database server: host should be localhost',
            default => "error $code",
        });
        continue;
    }
    foreach (['users', 'items', 'company_profile', 'data_versions'] as $table) {
        query('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->fetchColumn()
            ? $ok("table $table") : $bad("table $table is missing: run php bin/migrate.php --company=$companyCode");
    }
    $storage = storage_dir();
    is_dir($storage) ? (is_writable($storage) ? $ok('storage folder is writable') : $bad("storage folder is not writable")) : print("NOTE  no uploaded files yet\n");
    try {
        require_once "$root/src/brands.php";
        $ok('brands load (' . count(brands_list('', true)) . ' brands), next code ' . brand_next_code());
    } catch (Throwable $e) {
        $bad('reading brands: ' . get_class($e) . ' in ' . basename($e->getFile()) . ' line ' . $e->getLine() . ': ' . $e->getMessage());
    }
}
echo "\n";

// 5. Uploaded documents are written under storage/ (one folder per company)
$storage = config()['storage'];
is_dir($storage) && is_writable($storage) ? $ok('storage folder is writable') : $bad("storage folder is missing or not writable (create it next to config.php, permissions 755)");

// 6. Create a Company, in its own order (src/company_setup.php), without changing anything. $why: what would stop it
$why = [];
$reason = static function (Throwable $e): string {
    $code = $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? $e->getCode()) : 0;
    return match ($code) {
        1044 => 'its database user may not open this database (error 1044): check the user given to the database in hPanel',
        1045 => 'wrong database user or password (error 1045): they must match hPanel',
        1049 => 'this database does not exist (error 1049): its name is wrong or it was deleted',
        1146 => 'a table it needs is missing (error 1146)',
        1054 => 'a column it needs is missing (error 1054)',
        1203, 1226, 1040 => "too many connections at the moment (error $code): try again in a few minutes",
        2002, 2005 => "the database server cannot be reached (error $code): host should be localhost",
        default => $code ? "error $code" : get_class($e),
    };
};
$problem = static function (string $what) use (&$why, $bad): void {
    $why[] = $what;
    $bad($what);
};
echo "\n=== Create a Company ===\n";
if (!$config['creation']['enabled']) {
    $problem("creation is turned off ('enabled' => false under 'creation')");
}

echo "\nStep 1: every existing company's users (one that cannot be read stops Create a Company)\n";
foreach ($config['companies'] as $companyCode => $company) {
    $database = (string) ($company['database']['name'] ?? '?');
    try {
        $users = db_connect($company['database'])->query('SELECT username, password_hash FROM users')->fetchAll();
        $ok("$companyCode ($database): " . count($users) . ' user(s)');
    } catch (Throwable $e) {
        $problem("company $companyCode ($database), under 'companies': " . $reason($e));
    }
}
if (!$config['companies']) {
    print("NOTE  no companies are listed\n");
}

echo "\nStep 2: an empty spare database (needed on Hostinger shared hosting)\n";
$used = array_map(static fn ($c) => $c['database']['name'] ?? '', $config['companies']);
$usable = 0;
$spareProblems = [];
foreach ($config['spare_databases'] as $spare) {
    $name = (string) ($spare['name'] ?? '');
    $label = 'spare ' . ($name !== '' ? $name : '(no name)');
    $login = ['host' => (string) ($spare['host'] ?? $config['server']['host']), 'port' => (int) ($spare['port'] ?? $config['server']['port']), 'name' => $name,
        'user' => (string) ($spare['user'] ?? $config['server']['user']), 'pass' => (string) ($spare['pass'] ?? $config['server']['pass'])];
    $skipped = null;
    foreach (['name', 'user', 'pass'] as $key) {
        if ($login[$key] !== trim($login[$key])) {
            $skipped = "there is a space just inside the quotes of '$key'";
        }
    }
    if ($name === '') {
        $skipped = "it has no 'name'";
    } elseif (in_array($name, $used, true)) {
        $skipped = 'a company already uses it: ' . array_search($name, $used, true) . ". Remove it from 'spare_databases' only";
    } elseif ($skipped === null) {
        try {
            $tables = count(db_connect($login)->query('SHOW TABLES')->fetchAll());
            $skipped = $tables ? "it is not empty ($tables tables). Do not delete them before checking whose they are" : null;
        } catch (Throwable $e) {
            $skipped = $reason($e);
        }
    }
    if ($skipped === null) {
        $usable++;
        $ok("$label: empty and ready");
    } else {
        $spareProblems[] = "$label cannot be used: $skipped";
        print("SKIP  $label: $skipped\n");
    }
}
if (!$usable) {
    $problem('no spare database can be used' . ($spareProblems ? ': ' . implode('; ', $spareProblems) : " ('spare_databases' is empty)")
        . '. Only a server whose login may create databases (a VPS) can do without one');
}

echo "\nStep 3: the tables of the new company\n";
$migrations = glob("$root/migrations/*.sql") ?: [];
sort($migrations);
if (!$migrations) {
    $problem('the migrations folder next to public_html is missing or empty');
} else {
    print('NOTE  ' . count($migrations) . ' migration files, the newest is ' . basename(end($migrations)) . " (compare with the upload package)\n");
    $needed = ['is_admin', 'terms_conditions', 'proforma_invoices'];
    $sql = implode("\n", array_map(static fn ($file) => (string) file_get_contents($file), $migrations));
    $missing = array_filter($needed, static fn ($word) => !str_contains($sql, $word));
    $missing ? $problem('the migrations folder is old (nothing in it adds ' . implode(', ', $missing) . '): upload the latest one') : $ok('the migrations folder is up to date enough');
}

echo "\nStep 4: the new company's file folder\n";
$base = rtrim($storage, '/') . '/companies';
$parent = is_dir($base) ? $base : $storage;
is_dir($parent) && is_writable($parent) ? $ok('a company folder can be made in ' . basename($parent) . '/')
    : $problem('a company folder cannot be made: ' . basename($parent) . '/ is missing or not writable (permissions 755)');
$folders = array_map('basename', glob("$base/*", GLOB_ONLYDIR) ?: []);
$listed = array_map(static fn ($c) => basename((string) ($c['storage'] ?? '')), $config['companies']);
foreach ($folders as $folder) {
    if (!in_array($folder, $listed, true) && !isset($config['companies'][$folder])) {
        print("NOTE  storage/companies/$folder belongs to no company in companyconfig.php: a company may be missing from it. Keep the folder; a new company cannot take the code $folder\n");
    }
}
is_writable($root) && is_writable("$root/companyconfig.php") ? $ok('companyconfig.php can be saved')
    : $problem('companyconfig.php cannot be saved: it and the folder it is in must be writable');

echo "\n=== RESULT ===\n";
if ($why) {
    echo "Create a Company would stop because:\n";
    foreach ($why as $i => $what) {
        echo '  ' . ($i + 1) . ". $what\n";
    }
} else {
    echo "No problem found in the steps above. If it still fails, look at the PHP error log in hPanel at the time you pressed Create Company.\n";
}

echo "\nDone. Delete public_html/api/check-install.php now.\n";
