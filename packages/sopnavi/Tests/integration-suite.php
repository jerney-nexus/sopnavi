<?php
declare(strict_types=1);

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Authentication\CommandLineUserAuthentication;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\BootService;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Session\UserSessionManager;
use TYPO3\CMS\Core\Http\CookieScope;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\View\ViewFactoryData;
use TYPO3\CMS\Core\View\ViewFactoryInterface;
use TYPO3\CMS\Backend\History\RecordHistoryRollback;
use TYPO3\CMS\Backend\Form\NodeFactory;
use TYPO3\CMS\Workspaces\Authorization\WorkspacePublishGate;
use TYPO3\CMS\Workspaces\Event\AfterDataGeneratedForWorkspaceEvent;
use TYPO3\CMS\Workspaces\Event\GetVersionedDataEvent;
use TYPO3\CMS\Workspaces\Service\GridDataService;
use TYPO3\CMS\Workspaces\Service\StagesService;
use TYPO3\CMS\Workspaces\Service\WorkspaceService;
use TYPO3\CMS\Frontend\Page\CacheHashCalculator;
use Sopnavi\Site\Backend\WorkspaceActions;
use Sopnavi\Site\Backend\ReviewInbox;
use Sopnavi\Site\Command\PageContentCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Yaml\Yaml;

$testRoot = getenv('SOPNAVI_TEST_ROOT');
$testBase = getenv('SOPNAVI_TEST_BASE');
$token = getenv('SOPNAVI_TEST_TOKEN');
if (!is_string($testRoot) || realpath($testRoot) !== $testRoot
    || dirname($testRoot) !== realpath(sys_get_temp_dir())
    || !preg_match('/^sopnavi-integration-[a-f0-9]{32}$/D', basename($testRoot))
    || !is_string($testBase)
    || !preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{0,4}/$~D', $testBase)
    || !is_string($token) || !preg_match('/^[a-f0-9]{12}$/D', $token)
    || getenv('IS_DDEV_PROJECT') !== 'true'
    || getenv('TYPO3_PATH_APP') !== $testRoot || getenv('TYPO3_PATH_ROOT') !== $testRoot . '/public'
    || !is_file($testRoot . '/.sopnavi-integration-test')
) {
    throw new RuntimeException('Run this suite using Tests/integration.php.');
}
$loader = require dirname(__DIR__, 3) . '/vendor/autoload.php';
SystemEnvironmentBuilder::run(1, SystemEnvironmentBuilder::REQUESTTYPE_CLI);
$container = Bootstrap::init($loader)->get(BootService::class)->getContainer();
$container->get(BootService::class)->loadExtLocalconfDatabaseAndExtTables();
$connection = $container->get(ConnectionPool::class)->getConnectionByName('Default');
if ($connection->getParams()['driver'] !== 'pdo_sqlite') {
    throw new RuntimeException('Run only against a disposable SQLite installation, never production.');
}
$databasePath = realpath((string)($connection->getParams()['path'] ?? ''));
if ($databasePath === false || !str_starts_with($databasePath, $testRoot . '/var/')) {
    throw new RuntimeException('The test database must be inside the temporary test directory.');
}
$mailSender = "sopnavi-test-$token@example.invalid";
if (($GLOBALS['TYPO3_CONF_VARS']['MAIL']['transport'] ?? '') !== 'smtp'
    || ($GLOBALS['TYPO3_CONF_VARS']['MAIL']['transport_smtp_server'] ?? '') !== 'localhost:1025'
    || ($GLOBALS['TYPO3_CONF_VARS']['MAIL']['transport_smtp_encrypt'] ?? null) !== false
    || ($GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] ?? '') !== $mailSender
) {
    throw new RuntimeException('The test suite must use the local DDEV Mailpit transport.');
}
$mailpitMessages = static function () use ($mailSender): array {
    $query = http_build_query(['query' => 'from:' . $mailSender, 'limit' => 100]);
    $client = curl_init('http://127.0.0.1:8025/api/v1/search?' . $query);
    curl_setopt_array($client, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_PROXY => '']);
    $response = curl_exec($client);
    if ($response === false) {
        throw new RuntimeException('Mailpit API request failed: ' . curl_error($client));
    }
    $status = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
    if ($status !== 200) {
        throw new RuntimeException('Mailpit API returned HTTP ' . $status);
    }
    $result = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($result) || !is_array($result['messages'] ?? null)
        || !is_int($result['messages_count'] ?? null) || $result['messages_count'] !== count($result['messages'])
    ) {
        throw new RuntimeException('Mailpit returned an incomplete or invalid search result.');
    }
    $messages = [];
    foreach ($result['messages'] as $message) {
        if (!is_string($message['ID'] ?? null) || ($message['From']['Address'] ?? null) !== $mailSender) {
            throw new RuntimeException('Mailpit returned an unexpected message.');
        }
        $messages[$message['ID']] = $message;
    }
    ksort($messages);
    return $messages;
};
$hasRecipient = static function (array $messages, string $address): bool {
    foreach ($messages as $message) {
        foreach (['To', 'Cc', 'Bcc'] as $field) {
            foreach ($message[$field] ?? [] as $recipient) {
                if (($recipient['Address'] ?? null) === $address) {
                    return true;
                }
            }
        }
    }
    return false;
};
$site = $container->get(SiteFinder::class)->getSiteByIdentifier('main');
$base = rtrim((string)$site->getBase(), '/');
if ($base !== rtrim($testBase, '/')) {
    throw new RuntimeException('The configured site does not match the test server.');
}
Bootstrap::initializeBackendUser(CommandLineUserAuthentication::class);
Bootstrap::initializeBackendAuthentication();
$admin = $GLOBALS['BE_USER'];
$migrateContent = static function (bool $apply = true) use ($container): int {
    $command = new PageContentCommand($container->get(ConnectionPool::class));
    return $command->run(new ArrayInput($apply ? ['--apply' => true] : []), new BufferedOutput());
};
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
};
$_EXTKEY = 'sopnavi';
$EM_CONF = [];
require dirname(__DIR__) . '/ext_emconf.php';
$manifest = json_decode((string)file_get_contents(dirname(__DIR__) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
$check(
    $manifest['description'] === $EM_CONF[$_EXTKEY]['title'] . ' - ' . $EM_CONF[$_EXTKEY]['description'],
    'Composer description matches extension title and description'
);
$insert = static function (string $table, array $data) use ($connection): int {
    $connection->insert($table, $data);
    return (int)$connection->lastInsertId();
};
$write = static function (array $map, array $commands = [], bool $allowFailure = false): DataHandler {
    $handler = GeneralUtility::makeInstance(DataHandler::class);
    $handler->start($map, $commands);
    $handler->process_datamap();
    $handler->process_cmdmap();
    if (!$allowFailure && $handler->errorLog !== []) {
        throw new RuntimeException(implode("\n", $handler->errorLog));
    }
    return $handler;
};
$http = static function (\CurlHandle $client, string $path, ?array $post = null) use ($base): array {
    curl_setopt_array($client, [
        CURLOPT_URL => $base . $path, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEFILE => '',
        CURLOPT_POST => $post !== null,
    ]);
    if ($post !== null) {
        curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query($post));
    } else {
        curl_setopt($client, CURLOPT_HTTPGET, true);
    }
    $response = curl_exec($client);
    if ($response === false) {
        throw new RuntimeException(curl_error($client));
    }
    $size = curl_getinfo($client, CURLINFO_HEADER_SIZE);
    return [curl_getinfo($client, CURLINFO_HTTP_CODE), substr($response, $size), substr($response, 0, $size)];
};
$parse = static function (string $html): DOMXPath {
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
    return new DOMXPath($document);
};
$login = static function (\CurlHandle $client, string $username, string $password) use ($http, $parse): array {
    [$status, $html] = $http($client, '/anmelden');
    if ($status !== 200 || !str_contains($html, 'name="pass"')) {
        throw new RuntimeException('Login form did not render.');
    }
    $xpath = $parse($html);
    $form = $xpath->query('//form')->item(0);
    $post = [];
    foreach ($xpath->query('.//input', $form) as $node) {
        $post[$node->getAttribute('name')] = $node->getAttribute('value');
    }
    $post['user'] = $username;
    $post['pass'] = $password;
    return $http($client, $form->getAttribute('action'), $post);
};
$password = bin2hex(random_bytes(24));
$table = 'tx_sopnavi_domain_model_document';
$configuration = $site->getConfiguration()['sopnavi'];
$group = (int)$configuration['memberGroupId'];
$accounts = (int)$connection->fetchOne('SELECT pid FROM fe_groups WHERE uid = ?', [$group]);
$pid = (int)$connection->fetchOne("SELECT uid FROM pages WHERE title = 'SOPNavi Dokumente' AND deleted = 0");
$workspaceId = (int)$connection->fetchOne('SELECT uid FROM sys_workspace WHERE title = ?', ['SOPNavi Staging']);
if ($workspaceId < 1) {
    throw new RuntimeException('The staging workspace fixture is missing.');
}
$member = $other = $document = $hidden = $restricted = $fileId = $reference = $extraGroup = $preview = 0;
$imageFile = null;
$publicFile = null;
$imageFileId = $imageReference = 0;
$backendSession = null;
$editorSession = null;
$backendIds = [];
$previousWorkspaceNotifications = null;
$file = null;
$navigationParent = 0;
try {
    $check($migrateContent(false) === 2, 'Native content migration requires an explicit --apply');
    $check($migrateContent() === 0, 'Native content migration completes on the disposable installation');
    foreach (['intro', 'slogan', 'notice'] as $block) {
        $preview = '';
        foreach (['Header', 'Content', 'Footer'] as $section) {
            $view = $container->get(ViewFactoryInterface::class)->create(new ViewFactoryData(
                templateRootPaths: [dirname(__DIR__) . '/ContentBlocks/ContentElements/' . $block . '/templates/'],
                layoutRootPaths: ['EXT:content_blocks/Resources/Private/Layouts/Preview/' . $section],
            ));
            $view->assign('data', [
                'header' => 'Preview title', 'subheader' => 'Accent', 'bodytext' => '<p>Preview body</p>',
                'rawRecord' => ['header_layout' => 0],
            ]);
            $preview .= $view->render('backend-preview');
        }
        $check(substr_count($preview, 'sopnavi-' . $block . '-preview') === 1,
            'Content Block ' . $block . ' renders its backend preview once across Header, Content and Footer');
    }
    $hash = GeneralUtility::makeInstance(PasswordHashFactory::class)->getDefaultHashInstance('FE')->getHashedPassword($password);
    $member = $insert('fe_users', [
        'pid' => $accounts, 'username' => "test-member-$token", 'password' => $hash, 'usergroup' => (string)$group,
        'title' => 'Dr.', 'name' => '<Profile Name>', 'first_name' => 'Profile First', 'middle_name' => 'Profile Middle',
        'last_name' => 'Profile Last', 'email' => "profile-$token@example.invalid", 'telephone' => '0123456789',
        'fax' => '0987654321', 'company' => 'Profile Organisation', 'address' => "Profile Street\nSecond line",
        'zip' => '1234', 'city' => 'Profile City', 'country' => 'Profile Country', 'www' => 'https://example.invalid/profile',
    ]);
    $other = $insert('fe_users', ['pid' => $accounts, 'username' => "test-other-$token", 'password' => $hash, 'telephone' => '0']);
    $document = $insert($table, ['pid' => $pid, 'title' => "Visible-$token", 'bodytext' => '<p>Published bodyneedle</p>', 'category' => 'atemweg', 'tstamp' => time()]);
    $hidden = $insert($table, ['pid' => $pid, 'title' => "Hidden-$token", 'hidden' => 1]);
    $extraGroup = $insert('fe_groups', ['pid' => $accounts, 'title' => "Restricted-$token"]);
    $restricted = $insert($table, ['pid' => $pid, 'title' => "Restricted-$token", 'fe_group' => (string)$extraGroup]);
    $storageId = (int)$connection->fetchOne("SELECT uid FROM sys_file_storage WHERE name = 'SOPNavi Privat'");
    $storage = GeneralUtility::makeInstance(StorageRepository::class)->findByUid($storageId);
    $temp = tempnam($testRoot, 'sopnavi-fixture');
    file_put_contents($temp, "Unique attachmentneedle $token");
    $file = $storage->addFile($temp, $storage->getRootLevelFolder(), "test-$token.txt");
    $fileId = $file->getUid();
    $reference = $insert('sys_file_reference', [
        'pid' => $pid, 'uid_local' => $fileId, 'uid_foreign' => $document,
        'tablenames' => $table, 'fieldname' => 'attachments',
    ]);
    $connection->update($table, ['attachments' => 1], ['uid' => $document]);
    $imageBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true);
    if ($imageBytes === false) {
        throw new RuntimeException('Invalid image fixture.');
    }
    $temp = tempnam($testRoot, 'sopnavi-image');
    file_put_contents($temp, $imageBytes);
    $imageFile = $storage->addFile($temp, $storage->getRootLevelFolder(), "test-$token.png");
    $imageFileId = $imageFile->getUid();
    $imageReference = $insert('sys_file_reference', [
        'pid' => $pid, 'uid_local' => $imageFileId, 'uid_foreign' => $document,
        'tablenames' => $table, 'fieldname' => 'inline_images',
    ]);
    $profileReference = $insert('sys_file_reference', [
        'pid' => $accounts, 'uid_local' => $imageFileId, 'uid_foreign' => $member,
        'tablenames' => 'fe_users', 'fieldname' => 'image',
    ]);
    $connection->update('fe_users', ['image' => 1], ['uid' => $member]);
    $connection->update($table, [
        'inline_images' => 1,
        'bodytext' => '<p>Published bodyneedle</p><img src="/__sopnavi_image__/' . $imageFileId . '" alt="Fixture">',
    ], ['uid' => $document]);

    $anonymous = curl_init();
    if (class_exists(\NITSAN\NsT3AF\Mcp\Service\McpPathProvider::class)) {
        [$status] = $http($anonymous, '/mcp');
        $check($status === 401, 'Native MCP endpoint retains its independent token authentication');
    }
    [$status, , $headers] = $http($anonymous, '/');
    $check($status === 303 && str_contains($headers, '/anmelden') && str_contains($headers, 'no-store'), 'Anonymous requests redirect privately to login');
    [$status] = $http($anonymous, '/?q=attachmentneedle');
    $check($status === 303, 'Anonymous search is blocked');
    [$status] = $http($anonymous, '/anmelden?sopnaviProfileImage=' . $profileReference);
    $check($status === 404, 'Anonymous users cannot access a profile image');
    [$status] = $login($anonymous, "test-other-$token", $password);
    [$status] = $http($anonymous, '/');
    $check($status === 403, 'Authenticated non-members cannot read the library');
    [$status, $emptyProfile] = $http($anonymous, '/anmelden');
    [$imageStatus] = $http($anonymous, '/anmelden?sopnaviProfileImage=' . $profileReference);
    $check($status === 200 && !str_contains($emptyProfile, 'Profile First') && !str_contains($emptyProfile, 'class="account-image"')
        && !str_contains($emptyProfile, '<dt>E-Mail</dt>') && str_contains($emptyProfile, '<dt>Telefon</dt><dd>0</dd>') && $imageStatus === 404,
        'Profiles omit empty fields, preserve zero values and cannot access another user’s image');

    $client = curl_init();
    $login($client, "test-member-$token", $password);
    [$status, $profile, $profileHeaders] = $http($client, '/anmelden');
    $check($status === 200 && str_contains($profileHeaders, 'no-store')
        && str_contains($profile, "test-member-$token") && str_contains($profile, '&lt;Profile Name&gt;')
        && !str_contains($profile, '<Profile Name>') && !str_contains($profile, $hash) && !str_contains($profile, $password)
        && str_contains($profile, 'Profile First') && str_contains($profile, 'Profile Middle') && str_contains($profile, 'Profile Last')
        && str_contains($profile, 'Dr.') && str_contains($profile, "profile-$token@example.invalid")
        && str_contains($profile, '0123456789') && str_contains($profile, '0987654321')
        && str_contains($profile, 'Profile Organisation') && str_contains($profile, 'Profile Street')
        && str_contains($profile, 'Second line') && str_contains($profile, '1234') && str_contains($profile, 'Profile City')
        && str_contains($profile, 'Profile Country') && str_contains($profile, 'https://example.invalid/profile'),
        'Account displays populated profile fields safely and privately');
    $profileImage = $parse($profile)->query('//img[@class="account-image"]')->item(0);
    $check($profileImage !== null, 'Account displays its profile image');
    [$imageStatus, $profileImageBody, $imageHeaders] = $http($client, $profileImage->getAttribute('src'));
    $check($imageStatus === 200 && $profileImageBody === $imageBytes && str_contains($imageHeaders, 'no-store')
        && stripos($imageHeaders, 'Content-Type: image/png') !== false,
        'Profile image is served privately to its owner');
    file_put_contents($imageFile->getForLocalProcessing(false), 'invalid fixture image');
    [$imageStatus] = $http($client, $profileImage->getAttribute('src'));
    file_put_contents($imageFile->getForLocalProcessing(false), $imageBytes);
    $check($imageStatus === 415, 'Unsupported profile image content is rejected');
    [$status, $html, $headers] = $http($client, '/');
    $check($status === 200 && str_contains($html, "Visible-$token"), 'Team member sees published documents');
    $check(str_contains($html, 'Unser Wissen.') && str_contains($html, 'Ein Ort.')
        && str_contains($html, 'Redaktionell geprüft'), 'Native page content preserves the existing default wording');
    $settingsFile = Environment::getConfigPath() . '/sites/main/settings.yaml';
    $originalSettings = is_file($settingsFile) ? file_get_contents($settingsFile) : null;
    if ($originalSettings === false) {
        throw new RuntimeException('Could not back up disposable site settings.');
    }
    $sectionCopyPid = (int)$connection->fetchOne('SELECT uid FROM pages WHERE slug = ? AND deleted = 0', ['/hintergrundinformationen/regionalanaesthesie']);
    $copyPids = [1, (int)$configuration['loginPageId'], $sectionCopyPid];
    $copyRows = static function () use ($connection, $copyPids): array {
        return $connection->fetchAllAssociative('SELECT * FROM tt_content WHERE pid IN ('
            . implode(',', $copyPids) . ') AND colPos IN (10,20,30,31,32,90,91) AND t3ver_wsid = 0');
    };
    $originalRows = $copyRows();
    $overrides = ['sopnavi.testPreserved' => "preserved-$token"];
    foreach (['tagline', 'footer', 'libraryEyebrow', 'libraryTitle', 'libraryAccent', 'libraryDescription',
        'loginEyebrow', 'loginTitle', 'loginAccent', 'loginDescription', 'loginInstruction', 'loginHelp',
        'accountEyebrow', 'noticeTitle', 'noticeText'] as $key) {
        $overrides['sopnavi.editorial.' . $key] = "$key-$token";
    }
    $overrides['sopnavi.editorial.libraryDescription'] = "<script>library-$token</script>\nSecond line";
    $overrides['sopnavi.editorial.loginHelp'] = "<b>help-$token</b>\nContact the team";
    $overrides['sopnavi.editorial.loginAccent'] = '';
    unset($overrides['sopnavi.editorial.footer']);
    $overrides['sopnavi'] = ['editorial' => ['footer' => "footer-$token"], 'testPreservedNested' => "nested-$token"];
    $ordinaryText = 0;
    try {
        foreach ($originalRows as $row) {
            $connection->delete('tt_content', ['uid' => (int)$row['uid']]);
        }
        $settings = $originalSettings === null ? [] : (Yaml::parse($originalSettings) ?? []);
        GeneralUtility::makeInstance(SiteWriter::class)->writeSettings('main', array_replace($settings, $overrides));
        $check($migrateContent() === 0, 'Migration accepts saved editorial wording');
        $remainingSettings = Yaml::parseFile($settingsFile);
        $check(($remainingSettings['sopnavi.testPreserved'] ?? null) === "preserved-$token"
            && ($remainingSettings['sopnavi']['testPreservedNested'] ?? null) === "nested-$token"
            && !isset($remainingSettings['sopnavi.editorial.libraryTitle']) && !isset($remainingSettings['sopnavi']['editorial']),
            'Migration removes flat and nested editorial settings and preserves unrelated values');
        [$customStatus, $customHtml] = $http($client, '/');
        $customPage = $parse($customHtml);
        $check($customStatus === 200 && str_contains($customHtml, "libraryTitle-$token")
            && str_contains($customHtml, "libraryAccent-$token") && str_contains($customHtml, "libraryEyebrow-$token")
            && str_contains($customHtml, "noticeTitle-$token") && str_contains($customHtml, "noticeText-$token")
            && str_contains($customHtml, "tagline-$token") && str_contains($customHtml, "footer-$token"),
            'Migration preserves library, shared header/footer and notice wording as content records');
        $check(strpos($customHtml, "libraryEyebrow-$token") < strpos($customHtml, "libraryTitle-$token"),
            'Migration places the slogan before the introductory heading');
        $check($customPage->query('//section[contains(@class,"intro")]//script')->length === 0
            && str_contains($customHtml, "&lt;script&gt;library-$token&lt;/script&gt;")
            && $customPage->query('//section[contains(@class,"intro")]//p/br')->length === 1,
            'Migration preserves plain-text escaping and line breaks in rich-text content');
        [$loginStatus, $loginHtml] = $http(curl_init(), '/anmelden');
        $check($loginStatus === 200 && str_contains($loginHtml, "loginTitle-$token")
            && $parse($loginHtml)->query('//div[contains(@class,"intro")]//h1/br')->length === 0
            && !str_contains($loginHtml, 'Sicher im Team.') && str_contains($loginHtml, "loginEyebrow-$token")
            && str_contains($loginHtml, "loginDescription-$token") && str_contains($loginHtml, "loginInstruction-$token")
            && str_contains($loginHtml, "&lt;b&gt;help-$token&lt;/b&gt;")
            && !str_contains($loginHtml, "<b>help-$token</b>")
            && str_contains($loginHtml, "tagline-$token") && str_contains($loginHtml, "footer-$token"),
            'Public login preserves blank settings and renders native copy and shared public content');
        [$accountStatus, $accountHtml] = $http($client, '/anmelden');
        $check($accountStatus === 200 && str_contains($accountHtml, "accountEyebrow-$token"),
            'Authenticated account page uses its native account slogan');
        [$sectionStatus, $sectionCopy] = $http($client, '/hintergrundinformationen/regionalanaesthesie');
        $check($sectionStatus === 200 && str_contains($sectionCopy, '<h1>Regionalanästhesie</h1>')
            && str_contains($sectionCopy, "libraryEyebrow-$token")
            && !str_contains($sectionCopy, "libraryTitle-$token"),
            'Topic pages receive their own heading and introduction records');
        $introUid = (int)$connection->fetchOne('SELECT uid FROM tt_content WHERE pid = 1 AND colPos = 10 AND CType = ? AND deleted = 0', ['sopnavi_intro']);
        $sloganUid = (int)$connection->fetchOne('SELECT uid FROM tt_content WHERE pid = 1 AND colPos = 10 AND CType = ? AND deleted = 0', ['sopnavi_slogan']);
        $footerUid = (int)$connection->fetchOne('SELECT uid FROM tt_content WHERE pid = ? AND colPos = 91 AND deleted = 0', [(int)$configuration['loginPageId']]);
        $noticeUid = (int)$connection->fetchOne('SELECT uid FROM tt_content WHERE pid = 1 AND colPos = 20 AND deleted = 0');
        $connection->update('tt_content', ['CType' => 'text', 'layout' => 100], ['uid' => $introUid]);
        $connection->update('tt_content', ['CType' => 'text', 'layout' => 101, 'hidden' => 1], ['uid' => $sloganUid]);
        $legacyIntro = $connection->fetchAssociative('SELECT * FROM tt_content WHERE uid = ?', [$introUid]);
        $legacySlogan = $connection->fetchAssociative('SELECT * FROM tt_content WHERE uid = ?', [$sloganUid]);
        $check($migrateContent() === 0, 'Legacy layout-variant text elements convert to dedicated Content Blocks');
        foreach ([$introUid => [$legacyIntro, 'sopnavi_intro'], $sloganUid => [$legacySlogan, 'sopnavi_slogan']] as $uid => [$expected, $type]) {
            $actual = $connection->fetchAssociative('SELECT * FROM tt_content WHERE uid = ?', [$uid]);
            $expected['CType'] = $type;
            $expected['layout'] = 0;
            unset($actual['tstamp'], $expected['tstamp'], $actual['l18n_diffsource'], $expected['l18n_diffsource']);
            $changedFields = array_keys(array_diff_assoc($actual, $expected));
            $check($changedFields === [], 'Conversion preserves record identity, wording, sorting, visibility and access fields for '
                . $type . ($changedFields === [] ? '' : ' (changed: ' . implode(', ', $changedFields) . ')'));
        }
        $connection->update('tt_content', ['hidden' => 0], ['uid' => $sloganUid]);
        $ordinaryText = $insert('tt_content', [
            'pid' => 1, 'colPos' => 0, 'CType' => 'text', 'layout' => 100,
            'header' => "Ordinary-$token", 'bodytext' => "<p>Ordinary-body-$token</p>",
        ]);
        $check($migrateContent() === 0 && $connection->fetchOne('SELECT CType FROM tt_content WHERE uid = ?', [$ordinaryText]) === 'text',
            'Conversion leaves unrelated regular text elements outside the editorial areas unchanged');
        [$ordinaryStatus, $ordinaryHtml] = $http($client, '/');
        $ordinaryXpath = $parse($ordinaryHtml);
        $check($ordinaryStatus === 200
            && $ordinaryXpath->query('//*[@id="c' . $ordinaryText . '"][contains(@class,"frame-type-text")]//p')->length === 1
            && $ordinaryXpath->query('//*[@id="c' . $ordinaryText . '"]//h1')->length === 0,
            'Regular text with the former reserved layout number renders normally, not as a SOPNavi introduction');
        $write(['tt_content' => [
            $introUid => ['header' => "Edited-$token", 'subheader' => '', 'bodytext' => "<p>Rich <strong>team-$token</strong></p>"],
            $footerUid => ['hidden' => 1],
        ]], ['tt_content' => [$sloganUid => ['move' => -$introUid]]]);
        $beforeRerun = $copyRows();
        $check($migrateContent() === 0 && $copyRows() === $beforeRerun,
            'Rerunning migration neither duplicates nor overwrites edited, reordered or hidden native records');
        [$customStatus, $customHtml] = $http($client, '/');
        $customPage = $parse($customHtml);
        $check($customStatus === 200 && str_contains($customHtml, "Edited-$token")
            && $customPage->query('//section[contains(@class,"intro")]//h1/br')->length === 0
            && str_contains($customHtml, "<strong>team-$token</strong>")
            && strpos($customHtml, "Edited-$token") < strpos($customHtml, "libraryEyebrow-$token")
            && !str_contains($customHtml, "footer-$token"),
            'Native editing, rich text, blank subtitles, sorting and visibility control the rendered content');
        $localNotice = $insert('tt_content', [
            'pid' => $sectionCopyPid, 'colPos' => 20, 'CType' => 'text',
            'header_layout' => 100, 'bodytext' => "<p>Local-notice-$token</p>",
        ]);
        [$sectionStatus, $sectionCopy] = $http($client, '/hintergrundinformationen/regionalanaesthesie');
        $check($sectionStatus === 200 && str_contains($sectionCopy, "Local-notice-$token")
            && !str_contains($sectionCopy, "noticeText-$token"),
            'A normal local text element replaces the inherited editorial notice');
        $connection->update('tt_content', ['hidden' => 1], ['uid' => $localNotice]);
        [$sectionStatus, $sectionCopy] = $http($client, '/hintergrundinformationen/regionalanaesthesie');
        $check($sectionStatus === 200 && str_contains($sectionCopy, "noticeText-$token"),
            'Hiding a local notice restores native rootline inheritance');
        $connection->update('tt_content', ['header' => '', 'bodytext' => ''], ['uid' => $noticeUid]);
        [$customStatus, $customHtml] = $http($client, '/');
        $check($customStatus === 200 && $parse($customHtml)->query('//aside[contains(@class,"publication-note")]')->length === 0,
            'An empty editorial notice does not render an empty callout');
    } finally {
        if ($ordinaryText > 0) {
            $connection->delete('tt_content', ['uid' => $ordinaryText]);
        }
        foreach ($copyRows() as $row) {
            $connection->delete('tt_content', ['uid' => (int)$row['uid']]);
        }
        foreach ($originalRows as $row) {
            $connection->insert('tt_content', $row);
        }
        if ($originalSettings === null) {
            unlink($settingsFile);
        } elseif (file_put_contents($settingsFile, $originalSettings) === false) {
            throw new RuntimeException('Could not restore disposable site settings.');
        }
        $container->get(CacheManager::class)->flushCaches();
    }
    $credit = $parse($html)->query('//footer//a[@href="https://typo3.org"]');
    $check($credit->length === 1 && trim($credit->item(0)->textContent) === 'TYPO3'
        && str_contains($credit->item(0)->parentNode->textContent, 'This website is made with'), 'TYPO3 credit appears in the footer');
    $check(!str_contains($html, "Hidden-$token") && !str_contains($html, "Restricted-$token"), 'Hidden and group-restricted documents do not leak');
    $check(str_contains($headers, 'no-store') && str_contains($headers, 'de-CH'), 'Protected pages are non-cacheable and de-CH');
    [$status] = $http($client, '/?q%5B%5D=invalid');
    $check(in_array($status, [400, 404], true), 'Malformed search input is rejected by routing or application validation');
    [$status] = $http($client, '/?q=' . str_repeat('x', 201));
    $check($status === 400, 'Search input over 200 characters is rejected');
    [$status] = $http($client, '/?q=' . str_repeat('x', 200));
    $check($status === 200, 'Search input at the 200-character limit is accepted');
    $section = (int)$connection->fetchOne('SELECT uid FROM pages WHERE slug = ? AND deleted = 0', ['/hintergrundinformationen/regionalanaesthesie']);
    $navigationParent = (int)$connection->fetchOne('SELECT pid FROM pages WHERE uid = ?', [$section]);
    $check($section > 0 && $navigationParent > 0, 'Nested topic hierarchy is provisioned');
    $menu = $parse($html)->query('//nav[@aria-label="Hauptnavigation"]//details[summary="Hintergrundinformationen"]//a[.="Regionalanästhesie"]');
    $check($menu->length === 1, 'Cascading menu contains the nested notebook section');
    $legacyDetail = $parse($html)->query('//h3/a[contains(text(),"Visible-")]')->item(0)->getAttribute('href');
    $connection->update($table, ['navigation_page' => $section, 'slug' => "section-$token"], ['uid' => $document]);
    [$status, $sectionHtml] = $http($client, '/hintergrundinformationen/regionalanaesthesie');
    $check($status === 200 && str_contains($sectionHtml, "Visible-$token"), 'Nested topic lists its assigned published article');
    $sectionLink = $parse($sectionHtml)->query('//h3/a[contains(text(),"Visible-")]')->item(0)->getAttribute('href');
    $check(str_contains($sectionLink, "/hintergrundinformationen/regionalanaesthesie/section-$token") && !str_contains($sectionLink, '?'), 'Article URL uses its hierarchy and readable slug');
    [$status, $sectionDetail] = $http($client, $sectionLink);
    $check($status === 200 && str_contains($sectionDetail, 'Published bodyneedle'), 'Readable nested article route resolves');
    $imageNode = $parse($sectionDetail)->query('//div[contains(@class,"prose")]//img[@alt="Fixture"]')->item(0);
    $check($imageNode !== null && !str_contains($imageNode->getAttribute('src'), '/__sopnavi_image__/'), 'Inline image URL resolves to a protected application route');
    $sectionImage = $imageNode->getAttribute('src');
    $sectionDownload = $parse($sectionDetail)->query('//section[contains(@class,"attachments")]//a')->item(0)->getAttribute('href');
    [$imageStatus, $imageBody, $imageHeaders] = $http($client, $sectionImage);
    $check($imageStatus === 200 && $imageBody === $imageBytes && stripos($imageHeaders, 'Content-Type: image/png') !== false && str_contains($imageHeaders, 'no-store'), 'Members receive only the referenced private image with private headers');
    [$anonymousImageStatus] = $http(curl_init(), $sectionImage);
    $check($anonymousImageStatus === 303, 'Anonymous image access is blocked');
    $imageParts = parse_url($sectionImage);
    parse_str($imageParts['query'], $imageQuery);
    unset($imageQuery['cHash']);
    $imageQuery['tx_sopnavi_library']['file'] = $fileId;
    $queryString = http_build_query($imageQuery);
    $cacheHash = GeneralUtility::makeInstance(CacheHashCalculator::class)->generateForParameters($queryString . '&id=' . $section);
    [$status] = $http($client, $imageParts['path'] . '?' . $queryString . '&cHash=' . $cacheHash);
    $check($status === 404, 'Files not referenced as document images are not served');
    file_put_contents($imageFile->getForLocalProcessing(false), 'invalid fixture image');
    [$status] = $http($client, $sectionImage);
    file_put_contents($imageFile->getForLocalProcessing(false), $imageBytes);
    $check($status === 415, 'Invalid image content is rejected');
    $publicStorageId = (int)$connection->fetchOne('SELECT uid FROM sys_file_storage WHERE name = ?', ['Test public storage']);
    $publicStorage = GeneralUtility::makeInstance(StorageRepository::class)->findByUid($publicStorageId);
    $temp = tempnam($testRoot, 'sopnavi-public-fixture');
    file_put_contents($temp, $imageBytes);
    $publicFile = $publicStorage->addFile($temp, $publicStorage->getRootLevelFolder(), "test-public-$token.png");
    $connection->update('sys_file_reference', ['uid_local' => $publicFile->getUid()], ['uid' => $imageReference]);
    $connection->update('sys_file_reference', ['uid_local' => $publicFile->getUid()], ['uid' => $reference]);
    try {
        $imageQuery['tx_sopnavi_library']['file'] = $publicFile->getUid();
        $publicQuery = http_build_query($imageQuery);
        $publicHash = GeneralUtility::makeInstance(CacheHashCalculator::class)->generateForParameters($publicQuery . '&id=' . $section);
        [$publicImageStatus] = $http($client, $imageParts['path'] . '?' . $publicQuery . '&cHash=' . $publicHash);
        [$publicDownloadStatus] = $http($client, $sectionDownload);
        $check($publicImageStatus === 503 && $publicDownloadStatus === 503, 'Public storage is rejected for images and attachments');
    } finally {
        $connection->update('sys_file_reference', ['uid_local' => $imageFileId], ['uid' => $imageReference]);
        $connection->update('sys_file_reference', ['uid_local' => $fileId], ['uid' => $reference]);
    }
    $check(str_contains($sectionDetail, '<title>SOPNavi: Visible-' . $token . '</title>') && str_contains($sectionDetail, date('d.m.Y')), 'Article title and actual revision date render correctly');
    $breadcrumbs = $parse($sectionDetail)->query('//nav[@aria-label="Brotkrumennavigation"]')->item(0);
    $check($breadcrumbs !== null && str_contains($breadcrumbs->textContent, 'Hintergrundinformationen') && str_contains($breadcrumbs->textContent, 'Regionalanästhesie'), 'Article breadcrumbs expose its navigational path');
    [, $ancestorHtml] = $http($client, '/hintergrundinformationen');
    [, $unrelatedHtml] = $http($client, '/home');
    $check(str_contains($ancestorHtml, "Visible-$token") && !str_contains($unrelatedHtml, "Visible-$token"), 'Section listings include descendants but exclude unrelated topics');
    [, $searchSection] = $http($client, '/hintergrundinformationen/regionalanaesthesie?q=attachmentneedle');
    $searchForm = $parse($searchSection)->query('//form[@role="search"]')->item(0);
    $check(str_contains($searchSection, "Visible-$token") && str_contains($searchForm->getAttribute('action'), '/hintergrundinformationen/regionalanaesthesie'), 'Attachment search remains scoped to its topic');
    $anonymousSection = curl_init();
    [$status] = $http($anonymousSection, $sectionLink);
    $check($status === 303, 'Anonymous readable article links remain protected');
    $connection->update('pages', ['nav_hide' => 1], ['uid' => $navigationParent]);
    [, $menuHiddenHtml] = $http($client, '/');
    [$status] = $http($client, $sectionLink);
    $check($status === 200 && !str_contains($menuHiddenHtml, '<summary>Hintergrundinformationen</summary>'), 'Hide-in-menu affects navigation without revoking an otherwise authorised article');
    $connection->update('pages', ['nav_hide' => 0], ['uid' => $navigationParent]);
    $connection->update('pages', ['hidden' => 1], ['uid' => $navigationParent]);
    [, $hiddenSectionHtml] = $http($client, '/?q=attachmentneedle');
    [$detailStatus] = $http($client, $legacyDetail);
    [$downloadStatus] = $http($client, $sectionDownload);
    [$imageStatus] = $http($client, $sectionImage);
    $check(!str_contains($hiddenSectionHtml, "Visible-$token") && $detailStatus === 404 && $downloadStatus === 404 && $imageStatus === 404, 'Hiding a parent topic revokes search, detail, attachment and image access');
    $connection->update('pages', ['hidden' => 0, 'nav_hide' => 0], ['uid' => $navigationParent]);
    $connection->update($table, ['navigation_page' => 0, 'slug' => ''], ['uid' => $document]);
    [$status, $demoHtml] = $http($client, '/home/demo-artikelaufbau-und-navigation');
    $check($status === 200 && str_contains($demoHtml, 'DEMO: Artikelaufbau und Navigation') && str_contains($demoHtml, 'keine klinische Anweisung'), 'Original demonstration is published, clearly non-clinical and readable');
    $connection->update('fe_users', ['usergroup' => "$group,$extraGroup"], ['uid' => $member]);
    [, $privilegedHtml] = $http($client, '/');
    $privilegedLink = $parse($privilegedHtml)->query('//h3/a[contains(text(),"Restricted-")]')->item(0);
    $check($privilegedLink !== null, 'Additional group grants the intended document access');
    $connection->update('fe_users', ['usergroup' => (string)$group], ['uid' => $member]);
    [$restrictedStatus, $restrictedHtml] = $http($client, $privilegedLink->getAttribute('href'));
    $check($restrictedStatus === 404 && !str_contains($restrictedHtml, "Restricted-$token"), 'Revoked group access blocks previously valid detail links');
    $xpath = $parse($html);
    $link = $xpath->query('//h3/a[contains(text(),"Visible-")]')->item(0);
    $check($link !== null, 'Document detail link exists');
    $detail = $link->getAttribute('href');
    [$status, $html] = $http($client, $detail);
    $check($status === 200 && str_contains($html, 'Published bodyneedle'), 'Published document detail renders');
    $check(str_contains($html, 'Zuletzt bearbeitet: Nicht bekannt') && str_contains($html, 'Zuletzt geprüft: Nicht bekannt'),
        'Older articles without contributor data show unknown credits');
    $xpath = $parse($html);
    $download = $xpath->query('//a[contains(text(),"herunterladen")]')->item(0);
    $check($download !== null, 'Private attachment link exists');
    [$status, $text, $headers] = $http($client, $download->getAttribute('href'));
    $check($status === 200 && $text === "Unique attachmentneedle $token" && str_contains($headers, 'attachment;') && str_contains($headers, 'no-store'), 'Authorised download returns exactly the referenced private file');
    [$status] = $http(curl_init(), $download->getAttribute('href'));
    $check($status === 303, 'Private attachment cannot be downloaded anonymously');
    [$status, $html] = $http($client, '/?q=attachmentneedle');
    $check($status === 200 && str_contains($html, "Visible-$token"), 'Attachment full text is searchable (HTTP ' . $status . ')');
    [$status, $html] = $http($client, '/?q=bodyneedle&category=monitoring');
    $check(!str_contains($html, "Visible-$token"), 'Category filtering applies to search');
    $connection->update($table, ['hidden' => 1], ['uid' => $document]);
    [$status, $html] = $http($client, '/?q=attachmentneedle');
    $check(!str_contains($html, "Visible-$token"), 'Unpublished documents disappear from search immediately');
    [$status, $html] = $http($client, $download->getAttribute('href'));
    $check($status === 404 && !str_contains($html, 'attachmentneedle'), 'Unpublished document downloads are blocked');
    $connection->update($table, ['hidden' => 0], ['uid' => $document]);

    foreach (['Editors', 'Reviewers'] as $role) {
        $groupId = (int)$connection->fetchOne('SELECT uid FROM be_groups WHERE title = ?', ["SOPNavi Staging $role"]);
        $backendIds[$role] = $insert('be_users', ['pid' => 0, 'username' => "test-$role-$token", 'usergroup' => (string)$groupId, 'workspace_id' => $workspaceId]);
    }
    $reviewerGroup = (int)$connection->fetchOne('SELECT uid FROM be_groups WHERE title = ?', ['SOPNavi Staging Reviewers']);
    $editorGroup = (int)$connection->fetchOne('SELECT uid FROM be_groups WHERE title = ?', ['SOPNavi Staging Editors']);
    $connection->update('be_users', ['email' => "editor-$token@example.invalid"], ['uid' => $backendIds['Editors']]);
    $connection->update('be_users', ['realName' => 'Test Editor'], ['uid' => $backendIds['Editors']]);
    $backendIds['Editors2'] = $insert('be_users', [
        'pid' => 0, 'username' => "test-editor2-$token", 'usergroup' => (string)$editorGroup,
        'workspace_id' => $workspaceId, 'email' => "editor-$token@example.invalid",
    ]);
    $backendIds['Outside'] = $insert('be_users', [
        'pid' => 0, 'username' => "test-outside-$token", 'email' => "outside-$token@example.invalid",
    ]);
    $connection->update('be_users', ['email' => "reviewer-$token@example.invalid"], ['uid' => $backendIds['Reviewers']]);
    $connection->update('be_users', ['realName' => 'Test Reviewer'], ['uid' => $backendIds['Reviewers']]);
    $backendIds['Reviewers2'] = $insert('be_users', [
        'pid' => 0, 'username' => "test-reviewer2-$token", 'usergroup' => (string)$reviewerGroup,
        'workspace_id' => $workspaceId, 'email' => "reviewer2-$token@example.invalid",
    ]);
    $backendIds['DisabledReviewer'] = $insert('be_users', [
        'pid' => 0, 'username' => "test-disabled-$token", 'usergroup' => (string)$reviewerGroup,
        'workspace_id' => $workspaceId, 'disable' => 1, 'email' => "disabled-$token@example.invalid",
    ]);
    $previousWorkspaceNotifications = $connection->fetchAssociative(
        'SELECT publish_access, stagechg_notification, edit_allow_notificaton_settings, edit_notification_preselection, edit_notification_defaults, execute_allow_notificaton_settings, execute_notification_preselection, execute_notification_defaults FROM sys_workspace WHERE uid = ?',
        [$workspaceId]
    );
    $connection->update('sys_workspace', [
        'stagechg_notification' => 1,
        'publish_access' => 6,
        'edit_allow_notificaton_settings' => 3,
        'edit_notification_preselection' => 0,
        'edit_notification_defaults' => '',
        'execute_allow_notificaton_settings' => 3,
        'execute_notification_preselection' => 0,
        'execute_notification_defaults' => 'be_users_' . $backendIds['Outside'],
    ], ['uid' => $workspaceId]);
    $asRole = static function (string $role) use ($backendIds, $workspaceId): BackendUserAuthentication {
        $user = GeneralUtility::makeInstance(BackendUserAuthentication::class);
        $user->setBeUserByUid($backendIds[$role]);
        $user->fetchGroupData();
        $user->setWorkspace($workspaceId);
        $GLOBALS['BE_USER'] = $user;
        $context = GeneralUtility::makeInstance(Context::class);
        $context->setAspect('backend.user', new UserAspect($user));
        $context->setAspect('workspace', new WorkspaceAspect($workspaceId));
        return $user;
    };
    $editor = $asRole('Editors');
    $gate = new WorkspacePublishGate();
    $check($editor->workspace === $workspaceId && $editor->checkWorkspace(0) === false && !$gate->isGranted($editor, $workspaceId), 'Editor has draft access but cannot edit Live or publish');
    $check($editor->check('modules', 'records') && $editor->check('modules', 'workspaces_publish'), 'Editor can access TYPO3 14 Records and Publish modules');
    $check(!$editor->check('tables_modify', 'pages') && !$editor->check('tables_modify', 'tt_content'),
        'Article editors cannot modify native website pages or page-content records');
    $check(!($editor->getFilePermissions()['replaceFile'] ?? false) && !($editor->getFilePermissions()['writeFile'] ?? false), 'Editors cannot replace or overwrite referenced files');
    $check(in_array($storageId . ':/', array_column($editor->getFileMountRecords(), 'identifier'), true), 'Editor has a valid private-storage file mount');
    $handler = $write([
        $table => ['NEWtest' => ['pid' => $pid, 'title' => "Draft-$token", 'bodytext' => '<p>Draft only <span style="color:#00b050"><u>green underlined</u></span></p><p><img src="/__sopnavi_image__/' . $imageFileId . '" alt="Draft fixture"></p><table><tr><td style="background-color:#ff5050">red cell</td></tr></table>', 'attachments' => 'NEWattachment', 'inline_images' => 'NEWinline']],
        'sys_file_reference' => [
            'NEWattachment' => ['pid' => $pid, 'uid_local' => $fileId, 'uid_foreign' => 'NEWtest', 'tablenames' => $table, 'fieldname' => 'attachments'],
            'NEWinline' => ['pid' => $pid, 'uid_local' => $imageFileId, 'uid_foreign' => 'NEWtest', 'tablenames' => $table, 'fieldname' => 'inline_images'],
        ],
    ]);
    $draft = (int)$handler->substNEWwithIDs['NEWtest'];
    $check((int)$connection->fetchOne("SELECT t3ver_wsid FROM $table WHERE uid = ?", [$draft]) === $workspaceId, 'Editor creates versioned drafts in staging');
    $check($connection->fetchOne("SELECT last_editor FROM $table WHERE uid = ?", [$draft]) === 'Test Editor',
        'The draft records the last editor’s display name');
    $workspaceService = GeneralUtility::makeInstance(WorkspaceService::class);
    $attachmentDraft = (int)$handler->substNEWwithIDs['NEWattachment'];
    $storage->setUserPermissions($editor->getFilePermissions());
    $storage->addFileMount('/');
    $storage->setEvaluatePermissions(true);
    $publicStorage->setUserPermissions($editor->getFilePermissions());
    $publicStorage->setEvaluatePermissions(true);
    try {
        $versions = $workspaceService->selectVersionsInWorkspace($workspaceId, -99, $pid);
        $referenceIds = array_column($versions['sys_file_reference'] ?? [], 'uid');
        $check(in_array($attachmentDraft, $referenceIds, true), 'Editor can see a readable attachment revision without permission to overwrite the file');
        $connection->update('sys_file_reference', ['uid_local' => $publicFile->getUid()], ['uid' => $attachmentDraft]);
        $versions = $workspaceService->selectVersionsInWorkspace($workspaceId, -99, $pid);
        $check(!in_array($attachmentDraft, array_column($versions['sys_file_reference'] ?? [], 'uid'), true),
            'Attachment revisions outside the user file mounts remain inaccessible');
    } finally {
        $connection->update('sys_file_reference', ['uid_local' => $fileId], ['uid' => $attachmentDraft]);
        $storage->setEvaluatePermissions(false);
        $publicStorage->setEvaluatePermissions(false);
    }
    $gridRow = static function (BackendUserAuthentication $user, int $draft) use ($connection, $table, $gate, $workspaceId): array {
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->createFromUserPreferences($user);
        $stage = (int)$connection->fetchOne("SELECT t3ver_stage FROM $table WHERE uid = ?", [$draft]);
        $row = [
            'table' => $table, 'stage' => $stage,
            'value_nextStage' => $stage === StagesService::STAGE_EDIT_ID ? StagesService::STAGE_PUBLISH_ID : StagesService::STAGE_PUBLISH_EXECUTE_ID,
            'allowedAction_edit' => $user->check('tables_modify', $table),
            'allowedAction_publish' => $gate->isGranted($user, $workspaceId),
        ];
        $gridService = (new ReflectionClass(GridDataService::class))->newInstanceWithoutConstructor();
        $event = new AfterDataGeneratedForWorkspaceEvent($gridService, [$row], []);
        (new WorkspaceActions())($event);
        return $event->getData()[0];
    };
    $row = $gridRow($editor, $draft);
    $check(($row['actions']['nextstage']['enabled'] ?? true) && isset($row['actions']['nextstage'])
        && $row['actions']['publish']['visible'] === false, 'Editing draft offers stage submission instead of a misleading publish control');
    $gridService = (new ReflectionClass(GridDataService::class))->newInstanceWithoutConstructor();
    $unavailable = ['table' => $table, 'actions' => ['version' => ['enabled' => false], 'expand' => ['enabled' => false]]];
    $available = ['table' => $table, 'actions' => ['version' => ['enabled' => true], 'expand' => ['enabled' => true]]];
    $otherTable = ['table' => 'pages', 'actions' => ['version' => ['enabled' => false], 'expand' => ['enabled' => false]]];
    $event = new GetVersionedDataEvent($gridService, [], 0, 30, [$unavailable, $available, $otherTable]);
    (new WorkspaceActions())->hideUnavailableActions($event);
    [$unavailable, $available, $otherTable] = $event->getDataArrayPart();
    $check($unavailable['actions']['version']['visible'] === false && $unavailable['actions']['expand']['visible'] === false
        && !isset($available['actions']['version']['visible']) && !isset($available['actions']['expand']['visible'])
        && $otherTable['actions']['version']['visible'] === false && $otherTable['actions']['expand']['visible'] === false,
        'Unavailable page and relation controls are hidden; available controls are preserved');
    [$status, $html] = $http($client, '/');
    $check(!str_contains($html, "Draft-$token"), 'Unpublished workspace draft is invisible to readers');
    $connection->insert('sys_preview', ['keyword' => $token, 'endtime' => time() + 300, 'config' => json_encode(['fullWorkspace' => $workspaceId])]);
    $preview = 1;
    $previewClient = curl_init();
    $login($previewClient, "test-member-$token", $password);
    [$status] = $http($previewClient, '/?ADMCMD_prev=' . $token);
    $check($status === 403, 'Shared preview tokens cannot grant draft access to ordinary readers');
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $sessionManager = UserSessionManager::create('BE');
    $backendSession = $sessionManager->elevateToFixatedUserSession($sessionManager->createAnonymousSession(), $backendIds['Reviewers']);
    $reviewClient = curl_init();
    $login($reviewClient, "test-member-$token", $password);
    curl_setopt($reviewClient, CURLOPT_COOKIE, BackendUserAuthentication::getCookieName() . '=' . $backendSession->getJwt(new CookieScope('127.0.0.1', true, '/')));
    curl_setopt($reviewClient, CURLOPT_REFERER, $testBase . 'typo3/');
    [$status, $previewHtml] = $http($reviewClient, '/');
    $check($status === 200 && str_contains($previewHtml, "Draft-$token"), 'Authenticated editorial preview displays staging content (HTTP ' . $status . ')');
    $draftLink = $parse($previewHtml)->query('//h3/a[contains(text(),"Draft-")]')->item(0);
    $check($draftLink !== null, 'Draft preview has a detail link');
    [$status, $draftHtml] = $http($reviewClient, $draftLink->getAttribute('href'));
    $draftImage = $parse($draftHtml)->query('//img[@alt="Draft fixture"]')->item(0);
    $check($status === 200 && $draftImage !== null && $http($reviewClient, $draftImage->getAttribute('src'))[1] === $imageBytes, 'Editorial preview displays the referenced draft image');
    $submission = $write([], [$table => [$draft => ['version' => [
        'action' => 'setStage', 'stageId' => StagesService::STAGE_PUBLISH_ID, 'comment' => 'Please review',
    ]]]]);
    $recipients = array_column($submission->cmdmap[$table][$draft]['version']['notificationAlternativeRecipients'], 'email');
    $check(in_array("reviewer-$token@example.invalid", $recipients, true)
        && in_array("reviewer2-$token@example.invalid", $recipients, true)
        && !in_array("disabled-$token@example.invalid", $recipients, true),
        'Submission automatically includes every active reviewer in email recipients');
    $mail = $mailpitMessages();
    $check($hasRecipient($mail, "reviewer-$token@example.invalid")
        && $hasRecipient($mail, "reviewer2-$token@example.invalid"),
        'Review submission sends email to Mailpit for both reviewers');
    $inbox = new ReviewInbox($container->get(ConnectionPool::class));
    $firstInbox = $inbox->list($backendIds['Reviewers']);
    $secondInbox = $inbox->list($backendIds['Reviewers2']);
    $firstNotice = array_values(array_filter($firstInbox, static fn(array $item): bool => $item['document_title'] === "Draft-$token"));
    $secondNotice = array_values(array_filter($secondInbox, static fn(array $item): bool => $item['document_title'] === "Draft-$token"));
    $check(count($firstNotice) === 1 && count($secondNotice) === 1 && (int)$firstNotice[0]['read_at'] === 0
        && $firstNotice[0]['comment'] === 'Please review',
        'Each reviewer receives a separate unread backend notification');
    $check($inbox->mayAccess($asRole('Reviewers')), 'Reviewer is authorized to access the inbox');
    $asRole('Editors');
    curl_setopt($reviewClient, CURLOPT_REFERER, $testBase . 'typo3/');
    [$status, $backendHtml, $backendHeaders] = $http($reviewClient, '/typo3/');
    if ($status === 303 && preg_match('/^Location:\s*([^\r\n]+)/mi', $backendHeaders, $location)) {
        $path = parse_url(trim($location[1]), PHP_URL_PATH);
        $check(is_string($path) && str_starts_with($path, '/typo3/'), 'Backend redirects only within the TYPO3 installation');
        [$status, $backendHtml] = $http($reviewClient, trim($location[1]));
    }
    $inboxElement = $parse($backendHtml)->query('//*[@id="sopnavi-review-inbox"]')->item(0);
    $check($status === 200 && $inboxElement !== null, 'Reviewer sees the notification inbox in the backend toolbar (HTTP ' . $status . ')');
    $check($parse($backendHtml)->query('//*[contains(@class,"icon-actions-envelope") and contains(@class,"icon-size-small")]')->length === 1,
        'The notification toolbar uses the standard small envelope icon');
    $renderStatus = static function (int|string $uid, string $command) use ($table): string {
        $field = $GLOBALS['TCA'][$table]['columns']['attachment_status'];
        $node = GeneralUtility::makeInstance(NodeFactory::class)->create([
            'renderType' => $field['config']['renderType'],
            'fieldName' => 'attachment_status',
            'tableName' => $table,
            'databaseRow' => ['uid' => $uid],
            'command' => $command,
            'parameterArray' => ['fieldConf' => $field],
        ]);
        return $node->render()['html'];
    };
    $editHtml = $renderStatus($draft, 'edit');
    $check(str_contains($editHtml, "test-$token.txt: Volltext verfügbar")
        && !str_contains($editHtml, 'This is dummy output'),
        'Workspace FormEngine displays the saved attachment extraction status');
    $attachmentPath = $file->getForLocalProcessing(false);
    try {
        file_put_contents($attachmentPath, '');
        $editHtml = $renderStatus($draft, 'edit');
        $check(str_contains($editHtml, "test-$token.txt: FEHLER:"),
            'Workspace FormEngine reports attachment extraction failures');
    } finally {
        file_put_contents($attachmentPath, "Unique attachmentneedle $token");
    }
    $newHtml = $renderStatus('NEWfixture', 'new');
    $check(str_contains($newHtml, 'Nach dem Speichern werden die Anhänge geprüft.'),
        'New document FormEngine explains that attachments are checked after saving');
    $workspaceRouteFound = preg_match('/"workspace_dispatch"\s*:\s*("(?:\\\\.|[^"\\\\])*")/', $backendHtml, $routeMatch);
    $check($workspaceRouteFound === 1, 'Reviewer backend exposes the workspace dispatch route');
    $workspaceRoute = json_decode($routeMatch[1], true, flags: JSON_THROW_ON_ERROR);
    $publishViaAjax = static function (string $method, array $parameters) use ($reviewClient, $base, $workspaceRoute): array {
        $arguments = in_array($method, ['sendToNextStageWindow', 'sendToPrevStageWindow', 'publishSingleRecord'], true)
            ? $parameters : [$parameters];
        $payload = json_encode([['method' => $method, 'data' => $arguments]], JSON_THROW_ON_ERROR);
        curl_setopt_array($reviewClient, [
            CURLOPT_URL => $base . $workspaceRoute, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => false,
        ]);
        $response = curl_exec($reviewClient);
        $status = curl_getinfo($reviewClient, CURLINFO_HTTP_CODE);
        curl_setopt($reviewClient, CURLOPT_HTTPHEADER, []);
        return [$status, $response];
    };
    $directHandler = $write([
        $table => ['NEWdirect' => ['pid' => $pid, 'title' => "Direct-$token", 'attachments' => 'NEWdirectfile']],
        'sys_file_reference' => [
            'NEWdirectfile' => ['pid' => $pid, 'uid_local' => $fileId, 'uid_foreign' => 'NEWdirect', 'tablenames' => $table, 'fieldname' => 'attachments'],
        ],
    ]);
    $directDraft = (int)$directHandler->substNEWwithIDs['NEWdirect'];
    $directReference = (int)$directHandler->substNEWwithIDs['NEWdirectfile'];
    $editorRow = $gridRow($GLOBALS['BE_USER'], $directDraft);
    $directDenied = $write([], [$table => [$directDraft => ['version' => ['action' => 'publish', 'swapWith' => $directDraft]]]], true);
    $check(($editorRow['actions']['publish']['visible'] ?? true) === false
        && $directDenied->errorLog !== []
        && (int)$connection->fetchOne("SELECT t3ver_wsid FROM $table WHERE uid = ?", [$directDraft]) === $workspaceId,
        'Editors cannot directly publish Editing-stage documents');
    $reviewer = $asRole('Reviewers');
    $check(!$reviewer->check('tables_modify', 'pages') && !$reviewer->check('tables_modify', 'tt_content'),
        'Article reviewers cannot modify native website pages or page-content records');
    $reviewerRow = $gridRow($reviewer, $directDraft);
    $check($reviewerRow['allowedAction_publish'] && ($reviewerRow['actions']['publish']['visible'] ?? true),
        'Reviewers have a direct-publish action in Editing');
    $gridParameters = ['id' => $pid, 'depth' => 1, 'language' => 'all', 'stage' => -99, 'limit' => 30, 'start' => 0, 'query' => '', 'filterTxt' => ''];
    [$gridStatus, $gridResponse] = $publishViaAjax('getWorkspaceInfos', $gridParameters);
    $grid = json_decode($gridResponse, true, flags: JSON_THROW_ON_ERROR);
    $directGridRows = array_values(array_filter($grid[0]['result']['data'] ?? [], static fn(array $row): bool =>
        $row['table'] === $table && (int)$row['uid'] === $directDraft));
    $check($gridStatus === 200 && count($directGridRows) === 1
        && ($directGridRows[0]['actions']['publish']['enabled'] ?? false)
        && ($directGridRows[0]['actions']['publish']['visible'] ?? true),
        'The actual workspace grid exposes direct publication for reviewers');
    [$failedStatus, $failedResponse] = $publishViaAjax('publishSingleRecord', [$table, 2147483647, 2147483647]);
    $failedResult = json_decode($failedResponse, true, flags: JSON_THROW_ON_ERROR);
    $check($failedStatus === 500 && !empty($failedResult[0]['error']['message']),
        'Direct publication failures are reported to the backend instead of appearing successful');
    $mailBeforeDirect = array_keys($mailpitMessages());
    [$directStatus, $directResponse] = $publishViaAjax('publishSingleRecord', [$table, $directDraft, $directDraft]);
    $directResult = json_decode($directResponse, true, flags: JSON_THROW_ON_ERROR);
    $check($directStatus === 200 && empty($directResult[0]['result']['error'])
        && (int)$connection->fetchOne("SELECT t3ver_wsid FROM $table WHERE uid = ?", [$directDraft]) === 0
        && (int)$connection->fetchOne('SELECT t3ver_wsid FROM sys_file_reference WHERE uid = ?', [$directReference]) === 0
        && $inbox->list($backendIds['Editors']) === [] && array_keys($mailpitMessages()) === $mailBeforeDirect,
        'Direct publication publishes the document and its reference without notification');
    $asRole('Editors');
    $write([$table => [$directDraft => ['title' => "Direct-revision-$token"]]]);
    $directRevision = (int)$connection->fetchOne("SELECT uid FROM $table WHERE t3ver_oid = ? AND t3ver_wsid = ?", [$directDraft, $workspaceId]);
    $asRole('Reviewers');
    [$directStatus, $directResponse] = $publishViaAjax('publishSingleRecord', [$table, $directDraft, $directRevision]);
    $directResult = json_decode($directResponse, true, flags: JSON_THROW_ON_ERROR);
    $check($directRevision > 0 && $directStatus === 200 && empty($directResult[0]['result']['error'])
        && $connection->fetchOne("SELECT title FROM $table WHERE uid = ?", [$directDraft]) === "Direct-revision-$token",
        'Reviewers can directly publish revisions of existing articles');
    $asRole('Editors');
    $inboxUrl = $inboxElement->getAttribute('data-list');
    [$status, $inboxJson] = $http($reviewClient, $inboxUrl);
    $apiInbox = json_decode($inboxJson, true, flags: JSON_THROW_ON_ERROR);
    $check($status === 200 && $apiInbox['unread'] >= 1
        && in_array("Draft-$token", array_column($apiInbox['items'], 'document_title'), true)
        && str_contains((string)$apiInbox['items'][0]['url'], '/module/manage/workspaces'),
        'Reviewer can retrieve personal notifications through the backend route');
    parse_str((string)parse_url($apiInbox['items'][0]['url'], PHP_URL_QUERY), $reviewLinkQuery);
    $check((int)($reviewLinkQuery['id'] ?? 0) === $pid, 'The review link selects the document storage folder');
    [$reviewLinkStatus, $reviewLinkHtml] = $http($reviewClient, $apiInbox['items'][0]['url']);
    $check($reviewLinkStatus === 200 && str_contains($reviewLinkHtml, 'workspaces'),
        'The submission notification opens the publishing overview');
    $notificationId = (int)$firstNotice[0]['uid'];
    $check(!$inbox->markRead($backendIds['Reviewers2'], $notificationId),
        'A different reviewer cannot mark the notification as read');
    [$status] = $http($reviewClient, $inboxElement->getAttribute('data-read'), ['id' => $notificationId]);
    $check($status === 200
        && (int)$inbox->list($backendIds['Reviewers'])[0]['read_at'] > 0
        && (int)$inbox->list($backendIds['Reviewers2'])[0]['read_at'] === 0,
        'The backend route marks only the recipient’s notification as read');
    $editorSession = $sessionManager->elevateToFixatedUserSession($sessionManager->createAnonymousSession(), $backendIds['Editors']);
    $editorClient = curl_init();
    curl_setopt($editorClient, CURLOPT_REFERER, $testBase . 'typo3/');
    curl_setopt($editorClient, CURLOPT_COOKIE, BackendUserAuthentication::getCookieName() . '=' . $editorSession->getJwt(new CookieScope('127.0.0.1', true, '/')));
    [$status] = $http($editorClient, $inboxUrl);
    $check($status === 401 && $inbox->mayAccess($editor), 'Editors can access their own inbox but not another user’s route token');
    $write([], [$table => [$draft => ['version' => ['action' => 'setStage', 'stageId' => StagesService::STAGE_PUBLISH_ID]]]], true);
    $noOpNotices = array_filter($inbox->list($backendIds['Reviewers']), static fn(array $item): bool => $item['document_title'] === "Draft-$token");
    $check(count($noOpNotices) === 1, 'Repeating a submission at the same stage creates no duplicate inbox notification');
    $denied = $write([], [$table => [$draft => ['version' => ['action' => 'swap', 'swapWith' => $draft]]]], true);
    $check($denied->errorLog !== [] && (int)$connection->fetchOne("SELECT t3ver_wsid FROM $table WHERE uid = ?", [$draft]) === $workspaceId, 'Actual editor publication attempt is rejected');
    $deniedReturn = $write([], [$table => [$draft => ['version' => [
        'action' => 'setStage', 'stageId' => StagesService::STAGE_EDIT_ID,
    ]]]], true);
    $check($deniedReturn->errorLog !== []
        && (int)$connection->fetchOne("SELECT t3ver_stage FROM $table WHERE uid = ?", [$draft]) === StagesService::STAGE_PUBLISH_ID
        && $inbox->list($backendIds['Editors']) === [],
        'Editors cannot return a submitted document from the review stage');
    $reviewer = $asRole('Reviewers');
    $check($reviewer->checkWorkspace(0) === false && $gate->isGranted($reviewer, $workspaceId), 'Reviewer may publish but cannot bypass staging with Live editing');
    $returnRow = $gridRow($reviewer, $draft);
    $check(isset($returnRow['actions']['prevstage']), 'Reviewers have a return-for-correction action');
    [$gridStatus, $gridResponse] = $publishViaAjax('getWorkspaceInfos', $gridParameters);
    $grid = json_decode($gridResponse, true, flags: JSON_THROW_ON_ERROR);
    $returnGridRows = array_values(array_filter($grid[0]['result']['data'] ?? [], static fn(array $row): bool =>
        $row['table'] === $table && (int)$row['uid'] === $draft));
    $check($gridStatus === 200 && count($returnGridRows) === 1
        && ($returnGridRows[0]['actions']['prevstage']['visible'] ?? true)
        && ($returnGridRows[0]['actions']['prevstage']['enabled'] ?? true),
        'The actual workspace grid exposes return-for-correction');
    [$returnWindowStatus, $returnWindowResponse] = $publishViaAjax('sendToPrevStageWindow', [$draft, $table]);
    $returnWindow = json_decode($returnWindowResponse, true, flags: JSON_THROW_ON_ERROR);
    $check($returnWindowStatus === 200 && isset($returnWindow[0]['result']['comments'], $returnWindow[0]['result']['sendMailTo']),
        'Returning a submission uses TYPO3’s existing notification dialog');
    $mailBeforeReturn = $mailpitMessages();
    [$returnStatus, $returnResponse] = $publishViaAjax('sendToPrevStageExecute', [
        'affects' => ['table' => $table, 'uid' => $draft, 'nextStage' => StagesService::STAGE_EDIT_ID],
        'recipients' => [$backendIds['Editors']], 'comments' => 'Please correct', 'additional' => '',
    ]);
    $returnResult = json_decode($returnResponse, true, flags: JSON_THROW_ON_ERROR);
    $returned = $inbox->list($backendIds['Editors']);
    $check($returnStatus === 200 && ($returnResult[0]['result']['success'] ?? false)
        && (int)$connection->fetchOne("SELECT t3ver_stage FROM $table WHERE uid = ?", [$draft]) === StagesService::STAGE_EDIT_ID
        && count($returned) === 1 && $returned[0]['event_type'] === 'returned'
        && $returned[0]['comment'] === 'Please correct' && $inbox->list($backendIds['Editors2']) === []
        && $hasRecipient(array_diff_key($mailpitMessages(), $mailBeforeReturn), "editor-$token@example.invalid"),
        'Returning a submission notifies only the selected backend editor with the comment');
    [$status, $editorBackend, $editorHeaders] = $http($editorClient, '/typo3/');
    if ($status === 303 && preg_match('/^Location:\s*([^\r\n]+)/mi', $editorHeaders, $location)) {
        [$status, $editorBackend] = $http($editorClient, trim($location[1]));
    }
    $editorInbox = $parse($editorBackend)->query('//*[@id="sopnavi-review-inbox"]')->item(0);
    $check($status === 200 && $editorInbox !== null, 'The selected editor sees the backend inbox');
    [$status, $returnedJson] = $http($editorClient, $editorInbox->getAttribute('data-list'));
    $returnedData = json_decode($returnedJson, true, flags: JSON_THROW_ON_ERROR);
    $check($status === 200 && $returnedData['items'][0]['event_type'] === 'returned'
        && str_contains((string)$returnedData['items'][0]['url'], '/module/manage/workspaces'),
        'The return notification links to the document’s publishing overview');
    $asRole('Editors');
    $write([], [$table => [$draft => ['version' => ['action' => 'setStage', 'stageId' => StagesService::STAGE_PUBLISH_ID]]]]);
    $resubmissions = array_filter($inbox->list($backendIds['Reviewers']), static fn(array $item): bool => $item['document_title'] === "Draft-$token");
    $check(count($resubmissions) === 2, 'Resubmitting a returned article creates a new notification');
    $row = $gridRow($GLOBALS['BE_USER'], $draft);
    $check(!isset($row['actions']['nextstage']) && $row['actions']['publish']['visible'] === false, 'Editor cannot publish a submitted draft');
    $reviewer = $asRole('Reviewers');
    $row = $gridRow($reviewer, $draft);
    $check(isset($row['actions']['nextstage']) && $row['allowedAction_publish'] === true
        && ($row['actions']['publish']['visible'] ?? true) === false,
        'Reviewer publishes through the notification dialog after submission');
    $live = (int)$connection->fetchOne("SELECT t3ver_oid FROM $table WHERE uid = ?", [$draft]) ?: $draft;
    [$windowStatus, $windowResponse] = $publishViaAjax('sendToNextStageWindow', [$draft, $table, $live]);
    $windowData = json_decode($windowResponse, true, flags: JSON_THROW_ON_ERROR);
    $dialog = $windowData[0]['result'] ?? [];
    $check($windowStatus === 200 && isset($dialog['comments'], $dialog['sendMailTo'])
        && in_array($backendIds['Editors'], array_column($dialog['sendMailTo'], 'value')),
        'The publication dialog offers a comment field and editor recipient selection');
    [$publicationStatus, $publicationResponse] = $publishViaAjax('sendToNextStageExecute', [
        'affects' => ['table' => $table, 'uid' => $draft, 't3ver_oid' => $live, 'nextStage' => StagesService::STAGE_PUBLISH_EXECUTE_ID],
        'recipients' => [$backendIds['Editors'], $backendIds['Outside']],
        'comments' => 'Approved',
        'additional' => '',
    ]);
    $check($publicationResponse !== false && $publicationStatus === 200, 'Reviewer publishes through the workspace AJAX dialog');
    $editorNotifications = $inbox->list($backendIds['Editors']);
    $check(count($editorNotifications) === 2 && $editorNotifications[0]['event_type'] === 'published'
        && $editorNotifications[0]['comment'] === 'Approved'
        && $inbox->list($backendIds['Editors2']) === [],
        'Publication notifies only the selected backend user, even when email addresses are shared');
    $outside = GeneralUtility::makeInstance(BackendUserAuthentication::class);
    $outside->setBeUserByUid($backendIds['Outside']);
    $outside->fetchGroupData();
    $check($inbox->mayAccess($outside) && count($inbox->list($backendIds['Outside'])) === 1,
        'A selected recipient outside the workspace can access their personal notification');
    [$status, $editorJson] = $http($editorClient, $editorInbox->getAttribute('data-list'));
    $editorData = json_decode($editorJson, true, flags: JSON_THROW_ON_ERROR);
    $publicationUrl = $editorData['items'][0]['url'] ?? '';
    $parts = parse_url($publicationUrl);
    $publicationPath = ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    [$articleStatus, $articleHtml] = $http($client, $publicationPath);
    $check($status === 200 && $editorData['items'][0]['comment'] === 'Approved'
        && $articleStatus === 200 && str_contains($articleHtml, "Draft-$token"),
        'Publication inbox displays the comment and links directly to the published article');
    $check(str_contains($articleHtml, 'Zuletzt bearbeitet: Test Editor')
        && str_contains($articleHtml, 'Zuletzt geprüft: Test Reviewer'),
        'The published article credits its editor and publishing reviewer');
    $connection->update($table, ['navigation_page' => $section, 'slug' => "published-$token"], ['uid' => $live]);
    try {
        [$status, $editorJson] = $http($editorClient, $editorInbox->getAttribute('data-list'));
        $editorData = json_decode($editorJson, true, flags: JSON_THROW_ON_ERROR);
        $publicationUrl = $editorData['items'][0]['url'] ?? '';
        $parts = parse_url($publicationUrl);
        $publicationPath = ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        [$articleStatus, $articleHtml] = $http($client, $publicationPath);
        $check($status === 200 && str_contains($publicationPath, "/hintergrundinformationen/regionalanaesthesie/published-$token")
            && $articleStatus === 200 && str_contains($articleHtml, "Draft-$token"),
            'An editor in staging receives a live link to a published article on a restricted topic page');
    } finally {
        $connection->update($table, ['navigation_page' => 0, 'slug' => ''], ['uid' => $live]);
    }
    [$status, $html] = $http($client, '/');
    $check(str_contains($html, "Draft-$token"), 'Reviewer explicitly publishes editor draft');
    $xpath = $parse($html);
    $publishedDetail = $xpath->query('//h3/a[contains(text(),"Draft-")]')->item(0)->getAttribute('href');
    [$status, $html] = $http($client, $publishedDetail);
    $check(str_contains($html, "test-$token.txt"), 'Attachment references publish together with their document');
    $publishedImage = $parse($html)->query('//div[contains(@class,"prose")]//img[@alt="Draft fixture"]')->item(0);
    $check($publishedImage !== null && $http($client, $publishedImage->getAttribute('src'))[1] === $imageBytes, 'Inline image references publish together with their document');
    $rendered = $parse($html);
    $check($rendered->query('//span[contains(@style,"00b050")]/u[text()="green underlined"]')->length === 1 && $rendered->query('//td[contains(@style,"ff5050") and text()="red cell"]')->length === 1, 'Clinically meaningful formatting survives publication');
    $write([$table => [$live => ['title' => "Reviewer-own-$token"]]]);
    $ownDraft = (int)$connection->fetchOne("SELECT uid FROM $table WHERE t3ver_oid = ? AND t3ver_wsid = ?", [$live, $workspaceId]);
    $check($connection->fetchOne("SELECT last_editor FROM $table WHERE uid = ?", [$ownDraft]) === 'Test Reviewer'
        && $connection->fetchOne("SELECT last_reviewer FROM $table WHERE uid = ?", [$ownDraft]) === ''
        && $connection->fetchOne("SELECT last_editor FROM $table WHERE uid = ?", [$live]) === 'Test Editor'
        && $connection->fetchOne("SELECT last_reviewer FROM $table WHERE uid = ?", [$live]) === 'Test Reviewer',
        'Editing a draft updates its editor without changing live credits');
    $check(str_contains($renderStatus($live, 'edit'), "test-$token.txt: Volltext verfügbar")
        && str_contains($renderStatus($ownDraft, 'edit'), "test-$token.txt: Volltext verfügbar"),
        'Attachment status resolves references for both live and draft identifiers of a revision');
    $write([], [$table => [$ownDraft => ['version' => ['action' => 'setStage', 'stageId' => StagesService::STAGE_PUBLISH_ID]]]]);
    [$status, $inboxJson] = $http($reviewClient, $inboxUrl);
    $revisionInbox = json_decode($inboxJson, true, flags: JSON_THROW_ON_ERROR);
    $revisionNotice = array_values(array_filter($revisionInbox['items'], static fn(array $item): bool => $item['document_title'] === "Reviewer-own-$token"));
    parse_str((string)parse_url($revisionNotice[0]['url'] ?? '', PHP_URL_QUERY), $revisionLinkQuery);
    $check($status === 200 && count($revisionNotice) === 1 && (int)($revisionLinkQuery['id'] ?? 0) === $pid,
        'The review link selects the storage folder for an existing article revision');
    [$status] = $publishViaAjax('sendToSpecificStageExecute', [
        'affects' => [
            'nextStage' => StagesService::STAGE_PUBLISH_EXECUTE_ID,
            'elements' => [['table' => $table, 'uid' => $ownDraft, 't3ver_oid' => $live]],
        ],
        'recipients' => [$backendIds['Editors2']], 'comments' => 'Second approval', 'additional' => '',
    ]);
    $secondEditorNotifications = $inbox->list($backendIds['Editors2']);
    $check($status === 200 && count($secondEditorNotifications) === 1
        && $secondEditorNotifications[0]['comment'] === 'Second approval'
        && count($inbox->list($backendIds['Editors'])) === 2,
        'Bulk publication notifies only the selected user for an existing article revision');
    $check($connection->fetchOne("SELECT last_editor FROM $table WHERE uid = ?", [$live]) === 'Test Reviewer'
        && $connection->fetchOne("SELECT last_reviewer FROM $table WHERE uid = ?", [$live]) === 'Test Reviewer',
        'A reviewer publishing their own edit is credited in both roles');
    $asRole('Editors');
    $write([], [$table => [$live => ['version' => ['action' => 'new']]]]);
    $unchangedDraft = (int)$connection->fetchOne("SELECT uid FROM $table WHERE t3ver_oid = ? AND t3ver_wsid = ?", [$live, $workspaceId]);
    $check($unchangedDraft > 0 && $connection->fetchOne("SELECT last_editor FROM $table WHERE uid = ?", [$unchangedDraft]) === 'Test Reviewer',
        'Creating an unchanged draft preserves the previous editor');
    $asRole('Reviewers');
    $write([], [$table => [$live => ['version' => ['action' => 'publish', 'swapWith' => $unchangedDraft]]]]);
    $check($connection->fetchOne("SELECT last_editor FROM $table WHERE uid = ?", [$live]) === 'Test Reviewer',
        'Publishing an unchanged draft preserves the previous editor');
    [$status, $html] = $http($client, '/');
    $check(str_contains($html, "Reviewer-own-$token"), 'Reviewer can publish their own edits');
    $history = (int)$connection->fetchOne('SELECT COUNT(*) FROM sys_history WHERE tablename = ? AND recuid = ?', [$table, $live]);
    $check($history > 0, 'Native backend revision history is recorded');
    GeneralUtility::makeInstance(RecordHistoryRollback::class)->performRollback(
        "$table:$live:title",
        ['oldData' => ["$table:$live" => ['title' => "Draft-$token"]]],
        $GLOBALS['BE_USER'],
    );
    $restored = (int)$connection->fetchOne("SELECT uid FROM $table WHERE t3ver_oid = ? AND t3ver_wsid = ?", [$live, $workspaceId]);
    $check($restored > 0 && $connection->fetchOne("SELECT title FROM $table WHERE uid = ?", [$restored]) === "Draft-$token", 'History restoration creates a staging revision');
    $check($connection->fetchOne("SELECT title FROM $table WHERE uid = ?", [$live]) === "Reviewer-own-$token", 'Restoring history does not silently alter Live');
    $connection->update('fe_users', ['disable' => 1], ['uid' => $member]);
    [$status] = $http($client, '/');
    $check($status === 303, 'Disabling an account revokes an existing frontend session');
    echo "Integration suite passed.\n";
} finally {
    if ($navigationParent > 0) {
        $connection->update('pages', ['hidden' => 0], ['uid' => $navigationParent]);
    }
    $GLOBALS['BE_USER'] = $admin;
    GeneralUtility::makeInstance(Context::class)->setAspect('workspace', new WorkspaceAspect(0));
    if ($file !== null) {
        $storage->deleteFile($file);
    }
    if ($imageFile !== null) {
        $storage->deleteFile($imageFile);
    }
    if ($publicFile !== null) {
        $publicStorage->deleteFile($publicFile);
    }
    if ($reference) {
        $connection->delete('sys_file_reference', ['uid' => $reference]);
    }
    if ($fileId) {
        $connection->delete('sys_file_reference', ['uid_local' => $fileId]);
    }
    if ($imageReference) {
        $connection->delete('sys_file_reference', ['uid' => $imageReference]);
    }
    if ($imageFileId) {
        $connection->delete('sys_file_reference', ['uid_local' => $imageFileId]);
    }
    if ($preview) {
        $connection->delete('sys_preview', ['keyword' => $token]);
    }
    if ($extraGroup) {
        $connection->delete('fe_groups', ['uid' => $extraGroup]);
    }
    if ($backendSession !== null) {
        $sessionManager->removeSession($backendSession);
    }
    if ($editorSession !== null) {
        $sessionManager->removeSession($editorSession);
    }
    foreach ([$member, $other] as $uid) {
        if ($uid) {
            $connection->delete('fe_users', ['uid' => $uid]);
            $connection->delete('fe_sessions', ['ses_userid' => $uid]);
        }
    }
    foreach ($backendIds as $uid) {
        $connection->delete('tx_sopnavi_review_notification', ['recipient' => $uid]);
        $connection->delete('be_users', ['uid' => $uid]);
    }
    if ($previousWorkspaceNotifications !== null && $previousWorkspaceNotifications !== false) {
        $connection->update('sys_workspace', $previousWorkspaceNotifications, ['uid' => $workspaceId]);
    }
    $connection->executeStatement("DELETE FROM $table WHERE title LIKE ?", ['%' . $token]);
}
