<?php
declare(strict_types=1);

use Symfony\Component\Process\Process;

$project = dirname(__DIR__, 3);
require $project . '/vendor/autoload.php';

if (getenv('IS_DDEV_PROJECT') !== 'true') {
    throw new RuntimeException('Run the integration suite inside DDEV.');
}
$testToken = bin2hex(random_bytes(6));
$root = sys_get_temp_dir() . '/sopnavi-integration-' . bin2hex(random_bytes(16));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Could not create the integration test directory.');
}
$root = realpath($root);
if ($root === false) {
    throw new RuntimeException('Could not resolve the integration test directory.');
}
$server = null;
try {
    foreach (['public', 'config', 'config/system', 'var'] as $directory) {
        if (!mkdir($root . '/' . $directory, 0700)) {
            throw new RuntimeException('Could not create test directory: ' . $directory);
        }
    }
    if (file_put_contents($root . '/.sopnavi-integration-test', '') === false
        || !symlink($project . '/vendor', $root . '/vendor')
        || !copy($project . '/public/index.php', $root . '/public/index.php')
    ) {
        throw new RuntimeException('Could not prepare the isolated TYPO3 runtime.');
    }
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($socket === false) {
        throw new RuntimeException("Could not reserve a loopback port: $error ($errno)");
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    if ($address === false) {
        throw new RuntimeException('Could not determine the test server address.');
    }
    $base = 'http://' . $address . '/';
    $env = [
        'TYPO3_PATH_APP' => $root,
        'TYPO3_PATH_ROOT' => $root . '/public',
        'SOPNAVI_TEST_ROOT' => $root,
        'SOPNAVI_TEST_BASE' => $base,
        'SOPNAVI_TEST_TOKEN' => $testToken,
        'TYPO3_SETUP_ADMIN_PASSWORD' => 'A1!' . bin2hex(random_bytes(16)),
    ];
    $server = new Process([PHP_BINARY, '-S', $address, '-t', $root . '/public', $root . '/public/index.php'], $project, $env);
    $server->setTimeout(10);
    $server->start();
    $ready = $server->waitUntil(static fn (string $type, string $output): bool =>
        str_contains($output, 'Development Server') && str_contains($output, 'started')
    );
    if (!$ready || !$server->isRunning()) {
        throw new RuntimeException('Test server did not start: ' . $server->getErrorOutput());
    }
    $run = static function (array $command) use ($project, $env): void {
        $process = new Process($command, $project, $env, null, 300);
        $process->run(static function (string $type, string $buffer): void {
            fwrite($type === Process::ERR ? STDERR : STDOUT, $buffer);
        });
        if (!$process->isSuccessful()) {
            throw new RuntimeException('Integration command failed: ' . $process->getCommandLine());
        }
    };
    $run([$project . '/vendor/bin/typo3', 'setup', '--no-interaction', '--driver=sqlite',
        '--admin-username=sopnavi-test', '--admin-email=test@example.invalid', '--server-type=other',
        '--create-site=' . $base]);
    $settings = require $root . '/config/system/settings.php';
    $database = $settings['DB']['Connections']['Default']['path'] ?? '';
    if (!is_string($database) || !str_starts_with((string)realpath($database), $root . '/var/')) {
        throw new RuntimeException('Refusing to modify a database outside the test directory.');
    }
    if (!is_dir($root . '/public/fileadmin') && !mkdir($root . '/public/fileadmin', 0700)) {
        throw new RuntimeException('Could not create the public test storage.');
    }
    $sqlite = new PDO('sqlite:' . $database);
    $storageConfiguration = '<?xml version="1.0" encoding="utf-8" standalone="yes" ?>'
        . '<T3FlexForms><data><sheet index="sDEF"><language index="lDEF">'
        . '<field index="basePath"><value index="vDEF">fileadmin/</value></field>'
        . '<field index="pathType"><value index="vDEF">relative</value></field>'
        . '</language></sheet></data></T3FlexForms>';
    $statement = $sqlite->prepare(
        'INSERT INTO sys_file_storage (pid, name, driver, configuration, is_public, is_online, is_browsable, is_writable, is_default) VALUES (0, ?, ?, ?, 1, 1, 1, 1, 1)'
    );
    $statement->execute(['Test public storage', 'Local', $storageConfiguration]);
    if (!copy($project . '/config/sites/main/config.yaml.example', $root . '/config/sites/main/config.yaml.example')) {
        throw new RuntimeException('Could not copy the site configuration baseline.');
    }
    $additional = "<?php\n"
        . "\$GLOBALS['TYPO3_CONF_VARS']['MAIL']['transport'] = 'smtp';\n"
        . "\$GLOBALS['TYPO3_CONF_VARS']['MAIL']['transport_smtp_server'] = 'localhost:1025';\n"
        . "\$GLOBALS['TYPO3_CONF_VARS']['MAIL']['transport_smtp_encrypt'] = false;\n"
        . "\$GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] = " . var_export("sopnavi-test-$testToken@example.invalid", true) . ";\n";
    if (file_put_contents($root . '/config/system/additional.php', $additional) === false) {
        throw new RuntimeException('Could not configure the Mailpit transport.');
    }
    $run([$project . '/vendor/bin/typo3', 'sopnavi:configure', '--apply']);
    // The existing provisioning commands expect the staging workspace to have UID 5.
    if ($sqlite->exec("UPDATE sys_workspace SET uid = 5 WHERE title = 'SOPNavi Staging'") !== 1) {
        throw new RuntimeException('Could not prepare the staging workspace fixture.');
    }
    $sqlite = null;
    $run([$project . '/vendor/bin/typo3', 'sopnavi:navigation', '--apply', '--with-demo']);
    $run([PHP_BINARY, __DIR__ . '/integration-suite.php']);
} finally {
    if ($server !== null && $server->isRunning()) {
        $server->stop();
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($root);
}
