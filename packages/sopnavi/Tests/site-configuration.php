<?php
declare(strict_types=1);

use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Configuration\Loader\YamlFileLoader;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
SystemEnvironmentBuilder::run(1, SystemEnvironmentBuilder::REQUESTTYPE_CLI);

$directory = Environment::getVarPath() . '/sopnavi-site-test-' . bin2hex(random_bytes(6));
$siteDirectory = $directory . '/main';
if (!mkdir($siteDirectory, 0700, true)) {
    throw new RuntimeException('Could not create site configuration test directory.');
}
$local = $siteDirectory . '/config.yaml';
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

try {
    $source = Environment::getConfigPath() . '/sites/main/config.yaml.example';
    $loader = new YamlFileLoader(new NullLogger());
    $baseline = $loader->load($source);
    $configuration = $baseline;
    $configuration['base'] = 'https://local.example.invalid/';
    $configuration['sopnavi'] = ['memberGroupId' => 27, 'loginPageId' => 49];
    $configuration['customSetting'] = 'preserved';
    $configuration['routeEnhancers']['Other'] = ['type' => 'Simple', 'routePath' => '/other'];
    if (file_put_contents($local, Yaml::dump($configuration, 99, 2)) === false) {
        throw new RuntimeException('Could not create local site configuration.');
    }

    $resolved = $loader->load($local);
    $check($resolved['base'] === 'https://local.example.invalid/', 'Local base URL was not preserved.');
    $check($resolved['sopnavi']['memberGroupId'] === 27 && $resolved['sopnavi']['loginPageId'] === 49, 'Local IDs were not preserved.');
    $check($resolved['routeEnhancers']['SopnaviDocuments']['aspects']['document-title']['routeFieldName'] === 'slug', 'Baseline routing was not copied.');
    $check($resolved['languages'][0]['locale'] === 'de_CH.UTF-8', 'Baseline language was not copied.');

    $resolved['sopnavi']['loginPageId'] = 51;
    $resolved['routeEnhancers']['SopnaviDocuments'] = $baseline['routeEnhancers']['SopnaviDocuments'];
    (new SiteWriter($directory, new EventDispatcher(), $loader))->write('main', $resolved);
    $written = Yaml::parseFile($local);
    $check($written['base'] === 'https://local.example.invalid/' && $written['sopnavi']['memberGroupId'] === 27, 'SiteWriter lost environment-specific values.');
    $check($written['sopnavi']['loginPageId'] === 51 && $written['customSetting'] === 'preserved', 'SiteWriter lost local changes.');
    $check($written['routeEnhancers']['Other']['routePath'] === '/other', 'SiteWriter lost another route enhancer.');
    $check($written['routeEnhancers']['SopnaviDocuments'] === $baseline['routeEnhancers']['SopnaviDocuments'], 'SiteWriter changed or duplicated baseline routes.');
    $check($loader->load($source) === $baseline, 'Writing local configuration changed the baseline.');
    echo "PASS: site configuration baseline, local values and TYPO3 site writes.\n";
} finally {
    if (is_file($local)) {
        unlink($local);
    }
    rmdir($siteDirectory);
    rmdir($directory);
}
