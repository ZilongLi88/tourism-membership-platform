<?php

// Development/CI bootstrap only. Production roles and secrets are environment provisioning.
// Run with bootstrap-admin DB credentials. No passwords are accepted on command arguments.
use Dotenv\Dotenv;

require __DIR__.'/../vendor/autoload.php';
Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
$env = fn (string $key, string $fallback = '') => $_ENV[$key] ?? getenv($key) ?: $fallback;
$host = $env('DB_HOST', '127.0.0.1');
$database = $env('DB_DATABASE');
if (! in_array($host, ['127.0.0.1', 'localhost'], true) || ! in_array($database, ['tourism_platform_dev', 'tourism_platform_test'], true)) {
    throw new RuntimeException('Bootstrap is restricted to allowlisted local databases.');
}
$owner = $env('SCHEMA_OWNER_ROLE', 'tourism_schema_owner');
$runtime = $env('SCHEMA_RUNTIME_ROLE', 'tourism_runtime');
foreach ([$owner, $runtime] as $role) {
    if (! preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $role)) {
        throw new RuntimeException('Invalid local role identifier.');
    }
}
if ($owner === $runtime) {
    throw new RuntimeException('Owner and runtime must differ.');
}
$ownerPassword = $env('LOCAL_SCHEMA_OWNER_PASSWORD');
$runtimePassword = $env('LOCAL_SCHEMA_RUNTIME_PASSWORD');
if ($ownerPassword === '' || $runtimePassword === '') {
    throw new RuntimeException('Supply LOCAL_SCHEMA_OWNER_PASSWORD and LOCAL_SCHEMA_RUNTIME_PASSWORD through the bootstrap environment.');
}
$pdo = new PDO('pgsql:host='.$host.';port='.$env('DB_PORT', '5432').';dbname='.$database, $env('DB_USERNAME'), $env('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
foreach ([$owner => $ownerPassword, $runtime => $runtimePassword] as $role => $password) {
    $exists = $pdo->query('SELECT 1 FROM pg_roles WHERE rolname='.$pdo->quote($role))->fetchColumn();
    if (! $exists) {
        $pdo->exec('CREATE ROLE "'.$role.'" LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS PASSWORD '.$pdo->quote($password));
    }
    // Do not silently change attributes, memberships or passwords of an existing role.
    $unsafe = $pdo->query('SELECT rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls OR EXISTS (SELECT 1 FROM pg_auth_members WHERE member=pg_roles.oid) FROM pg_roles WHERE rolname='.$pdo->quote($role))->fetchColumn();
    if ($unsafe) {
        throw new RuntimeException('Existing role is not a standalone restricted identity: '.$role);
    }
}
$pdo->exec('ALTER DATABASE "'.$database.'" OWNER TO "'.$owner.'"');
$pdo->exec('ALTER SCHEMA public OWNER TO "'.$owner.'"');
foreach ($pdo->query("SELECT quote_ident(c.relname) AS name,c.relkind FROM pg_class c WHERE c.relnamespace='public'::regnamespace AND c.relkind IN ('r','S') ORDER BY c.relkind DESC") as $row) {
    $pdo->exec('ALTER '.($row['relkind'] === 'S' ? 'SEQUENCE' : 'TABLE').' public.'.$row['name'].' OWNER TO "'.$owner.'"');
}
foreach ($pdo->query("SELECT p.oid::regprocedure::text AS signature FROM pg_proc p WHERE p.pronamespace='public'::regnamespace") as $row) {
    $pdo->exec('ALTER FUNCTION '.$row['signature'].' OWNER TO "'.$owner.'"');
}
$pdo->commit();
echo "Local owner/runtime roles provisioned; existing object ownership assigned to the schema owner.\n";
