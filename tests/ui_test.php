<?php
declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run the tests with: myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/autoload.php';

use MyPHP\Tests\Headless;
use MyPHP\UI\Content;
use MyPhpTg\AppState;
use function MyPHP\Tests\{check, same};

$tmpDir = sys_get_temp_dir() . '/myphp-tg-ui-' . bin2hex(random_bytes(4));
$state = new AppState($tmpDir);

$h = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 390, 844);
$h->rt->touch = true;
$h->frame();

// Starts on Accounts tab when no profiles exist
same('accounts', $state->tab, 'starts on accounts tab');
check($h->byText('Create Profile') !== null, 'Create Profile button renders');

// Cycle device fingerprint preset via UI button
$h->clickText('Next Device Preset');
$h->frame();
same('SM-S928B', $state->formDeviceModel, 'device preset cycled to Galaxy S24 Ultra');

// Create an isolated profile with a VLESS URI
$state->formName = 'US Work';
$state->formApiId = '100001';
$state->formApiHash = 'abcdef0123456789';
$state->formProxyUri = 'vless://11111111-2222-3333-4444-555555555555@us.example.com:443?security=reality&sni=www.apple.com&pbk=KEY';
$h->clickText('Create Profile');
$h->frame();

same(1, $state->profiles->count(), 'profile created');
check($h->byText('● US Work') !== null, 'created profile listed as active: ' . json_encode($h->texts()));

// Switch to Engine tab and confirm isolated route is displayed
$state->tab = 'engine';
$h->frame();
check($h->byText('US Work: 127.0.0.1:20001 → VLESS · us.example.com:443') !== null, 'engine tab shows isolated route');

@unlink("$tmpDir/profiles.json");
@rmdir($tmpDir);

exit(empty($GLOBALS['failures']) ? 0 : 1);