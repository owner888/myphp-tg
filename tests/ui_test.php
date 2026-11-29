<?php
declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run the tests with: myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/tg_autoload.php';

use MyPHP\Tests\Headless;
use MyPHP\UI\Content;
use MyPhpTg\AppState;
use function MyPHP\Tests\{check, same};

$tmpDir = sys_get_temp_dir() . '/myphp-tg-ui-' . bin2hex(random_bytes(4));
$state = new AppState($tmpDir);

$h = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 390, 844);
$h->rt->touch = true;
$h->frame();

same('accounts', $state->tab, 'starts on accounts tab');
check($h->byText('No Accounts') !== null, 'empty Accounts page renders ContentUnavailableView');
$addBtn = $h->byLabel('Add Account');
check($addBtn !== null, 'toolbar plus button renders');

$h->clickOn($addBtn);
$h->frame();
check($h->byText('Done') !== null, 'Add Account opens clean form with toolbar Done button');
$state->cycleFingerprintPreset();
$h->frame();
same('SM-S928B', $state->formDeviceModel, 'device preset cycled to Galaxy S24 Ultra');

$state->formName = 'US Work';
$state->formApiId = '100001';
$state->formApiHash = 'abcdef0123456789';
$state->formProxyUri = 'socks5://user:pass@us.example.com:1080';
$state->formUseTestDc = true;
$state->formAiEnabled = true;
$state->formAiApiKey = 'sk-test';
$state->formAiModel = 'deepseek-chat';
$state->formAiTranslateTo = 'zh-CN';
$state->saveProfileForm();
$h->frame();

same(1, $state->profiles->count(), 'profile created');
check($h->byText('● US Work [TestDC]') !== null, 'created profile listed with TestDC badge');

$p = $state->profiles->all()[0];
$state->startEditProfile($p->id);
$h->frame();
same($p->id, $state->editingProfileId, 'entered edit mode');
check($h->byText('Save') !== null, 'toolbar Save button renders in edit mode');
$state->formAiTranslateTo = 'en';
$state->saveProfileForm();
$h->frame();
same('en', $state->profiles->get($p->id)?->ai->autoTranslateTo, 'edited AI config persisted');

$state->tab = 'engine';
$h->frame();
check($h->byText('SOCKS5 · us.example.com:1080 · SM-S928B') !== null, 'engine tab shows per-account proxy');

@unlink("$tmpDir/profiles.json");
@rmdir($tmpDir);

exit(empty($GLOBALS['failures']) ? 0 : 1);