<?php
declare(strict_types=1);

use MyPHP\{App, Logger, PathName, Window, WindowOptions};
use MyPHP\UI\Content;
use MyPhpTg\AppState;

require __DIR__ . '/boot.php';
require __DIR__ . '/src/tg_autoload.php';

App::setName('myphp-tg');

App::whenReady(function () {
    $dataRoot = App::path(PathName::AppData) . '/myphp-tg';
    $state = new AppState($dataRoot);

    Logger::debug('myphp-tg', 'native engines: singbox=' . ($state->singBox->available ? 'v' . $state->singBox->version() : 'err:' . $state->singBox->loadError)
        . ' tdlib=' . ($state->td->ffi->available ? 'v' . $state->td->ffi->version() : 'err:' . $state->td->ffi->loadError));

    $win = new Window(new WindowOptions(
        title: 'myphp-tg',
        width: 420,
        height: 780,
        content: Content::file(__DIR__ . '/view.php', $state),
    ));

    // Non-blocking 16ms TDLib update drain loop (weak reference avoids cycle)
    $stateRef = WeakReference::create($state);
    $winRef = WeakReference::create($win);
    $poll = null;
    $poll = static function () use (&$poll, $stateRef, $winRef): void {
        $s = $stateRef->get();
        $w = $winRef->get();
        if ($s === null || $w === null) {
            $poll = null;
            return;
        }
        if ($s->td->pollOnce(64) > 0) {
            $s->revision++;
        }
        App::after(0.016, $poll);
    };
    App::after(0.016, $poll);
});

App::run();