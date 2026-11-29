<?php
declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run the tests with: myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/tg_autoload.php';

use MyPhpTg\Profile\AccountProfile;
use MyPhpTg\Profile\DeviceFingerprint;
use MyPhpTg\Profile\ProfileStore;
use MyPhpTg\Profile\ProxyConfig;
use MyPhpTg\Proxy\SingBox;
use function MyPHP\Tests\{check, same};

// 1. Proxy URI parsing (VLESS Reality, Hysteria2, Shadowsocks, SOCKS5)
$vless = ProxyConfig::fromUri('vless://11111111-2222-3333-4444-555555555555@us.example.com:443?security=reality&sni=www.apple.com&fp=chrome&pbk=PUBKEY123&sid=abcd&flow=xtls-rprx-vision');
same('vless', $vless->type, 'VLESS scheme parsed');
$vlessOut = $vless->toSingBoxOutbound('out-a');
same('us.example.com', $vlessOut['server'], 'VLESS server');
same('xtls-rprx-vision', $vlessOut['flow'], 'VLESS flow');
same('PUBKEY123', $vlessOut['tls']['reality']['public_key'] ?? '', 'VLESS Reality pbk');
same('chrome', $vlessOut['tls']['utls']['fingerprint'] ?? '', 'VLESS uTLS fingerprint');

$hy2 = ProxyConfig::fromUri('hy2://secretpass@jp.example.com:8443?sni=jp.example.com&obfs=salamander&obfs-password=obfspw');
same('hysteria2', $hy2->type, 'Hysteria2 scheme parsed');
$hy2Out = $hy2->toSingBoxOutbound('out-b');
same('salamander', $hy2Out['obfs']['type'] ?? '', 'Hysteria2 obfs');

$ss = ProxyConfig::fromUri('ss://' . base64_encode('aes-256-gcm:mypw') . '@sg.example.com:8388');
same('shadowsocks', $ss->type, 'Shadowsocks base64 parsed');
same('aes-256-gcm', $ss->extra['method'] ?? '', 'SS method');
same('mypw', $ss->password, 'SS password');

// 2. Multi-account isolation: unique local ports + strict inbound->outbound routing
$tmpDir = sys_get_temp_dir() . '/myphp-tg-test-' . bin2hex(random_bytes(4));
$store = new ProfileStore($tmpDir);

$p1 = new AccountProfile(
    id: 'acc1',
    name: 'US Work',
    localPort: $store->nextLocalPort(),
    apiId: 12345,
    apiHash: 'hash1',
    fingerprint: DeviceFingerprint::fromPreset(0),
    proxy: $vless,
);
$store->saveProfile($p1);

$p2 = new AccountProfile(
    id: 'acc2',
    name: 'JP Personal',
    localPort: $store->nextLocalPort(),
    apiId: 67890,
    apiHash: 'hash2',
    fingerprint: DeviceFingerprint::fromPreset(1),
    proxy: $hy2,
);
$store->saveProfile($p2);

same(20001, $p1->localPort, 'first account gets port 20001');
same(20002, $p2->localPort, 'second account gets port 20002');
check($p1->dbDir($tmpDir) !== $p2->dbDir($tmpDir), 'distinct TDLib db directories');

$cfg = SingBox::buildConfig($store->all());
same(2, count($cfg['inbounds']), 'two isolated local SOCKS5 inbounds');
same(2, count($cfg['route']['rules']), 'two strict inbound->outbound rules');
same(['in-acc1'], $cfg['route']['rules'][0]['inbound'], 'rule 0 matches acc1 inbound');
same('out-acc1', $cfg['route']['rules'][0]['outbound'], 'rule 0 routes to acc1 outbound');
same(['in-acc2'], $cfg['route']['rules'][1]['inbound'], 'rule 1 matches acc2 inbound');
same('out-acc2', $cfg['route']['rules'][1]['outbound'], 'rule 1 routes to acc2 outbound');

// 3. Reload persistence
$reloaded = new ProfileStore($tmpDir);
same(2, $reloaded->count(), 'profiles persisted to disk');
same('SM-S928B', $reloaded->get('acc2')?->fingerprint->deviceModel, 'device fingerprint persisted');

@unlink("$tmpDir/profiles.json");
@rmdir($tmpDir);

exit(empty($GLOBALS['failures']) ? 0 : 1);