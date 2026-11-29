<?php
declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run the tests with: myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/tg_autoload.php';

use MyPhpTg\Profile\AccountProfile;
use MyPhpTg\Profile\DeviceFingerprint;
use MyPhpTg\Profile\ProfileStore;
use MyPhpTg\Profile\ProxyConfig;
use function MyPHP\Tests\{check, same};

// 1. TDLib native proxy URI parsing (SOCKS5, HTTP, MTProto)
$socks = ProxyConfig::fromUri('socks5://alice:s3cr3t@us.example.com:1080');
same('socks5', $socks->type, 'SOCKS5 scheme parsed');
$tdSocks = $socks->toTdlibAddProxy();
same('addProxy', $tdSocks['@type'] ?? '', 'TDLib addProxy type');
same('proxyTypeSocks5', $tdSocks['type']['@type'] ?? '', 'TDLib proxyTypeSocks5');
same('alice', $tdSocks['type']['username'] ?? '', 'SOCKS5 username');
same('s3cr3t', $tdSocks['type']['password'] ?? '', 'SOCKS5 password');

$http = ProxyConfig::fromUri('http://bob:pw@eu.example.com:8080');
same('http', $http->type, 'HTTP scheme parsed');
$tdHttp = $http->toTdlibAddProxy();
same('proxyTypeHttp', $tdHttp['type']['@type'] ?? '', 'TDLib proxyTypeHttp');

$mtp = ProxyConfig::fromUri('tg://proxy?server=mtp.example.com&port=443&secret=dd000102030405060708090a0b0c0d0e0f');
same('mtproto', $mtp->type, 'MTProto tg://proxy parsed');
$tdMtp = $mtp->toTdlibAddProxy();
same('proxyTypeMtproto', $tdMtp['type']['@type'] ?? '', 'TDLib proxyTypeMtproto');
same('dd000102030405060708090a0b0c0d0e0f', $tdMtp['type']['secret'] ?? '', 'MTProto secret');

same(null, ProxyConfig::direct()->toTdlibAddProxy(), 'Direct proxy returns null');

// 2. Multi-account isolation & persistence
$tmpDir = sys_get_temp_dir() . '/myphp-tg-test-' . bin2hex(random_bytes(4));
$store = new ProfileStore($tmpDir);

$p1 = new AccountProfile(
    id: 'acc1',
    name: 'US Work',
    apiId: 12345,
    apiHash: 'hash1',
    fingerprint: DeviceFingerprint::fromPreset(0),
    proxy: $socks,
);
$store->saveProfile($p1);

$p2 = new AccountProfile(
    id: 'acc2',
    name: 'EU Personal',
    apiId: 67890,
    apiHash: 'hash2',
    fingerprint: DeviceFingerprint::fromPreset(1),
    proxy: $mtp,
);
$store->saveProfile($p2);

check($p1->dbDir($tmpDir) !== $p2->dbDir($tmpDir), 'distinct TDLib db directories');

$reloaded = new ProfileStore($tmpDir);
same(2, $reloaded->count(), 'profiles persisted to disk');
same('SM-S928B', $reloaded->get('acc2')?->fingerprint->deviceModel, 'device fingerprint persisted');
same('mtproto', $reloaded->get('acc2')?->proxy->type, 'proxy persisted');

@unlink("$tmpDir/profiles.json");
@rmdir($tmpDir);

exit(empty($GLOBALS['failures']) ? 0 : 1);