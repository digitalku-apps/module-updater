<?php

use Digitalku\Modules\Updater\FileSwap;
use Illuminate\Support\Facades\File;

it('replaces files, keeps preserved paths and can restore', function () {
    $root = $this->root;
    $source = $root.'-src';
    $rollback = $root.'-rollback';
    makeTree($root, ['.env' => 'SECRET=1', 'app.json' => 'old', 'src/old.php' => 'old', 'storage/data.txt' => 'keep', 'public/index.php' => 'old', 'public/storage/a.jpg' => 'img', 'extra.txt' => 'mine']);
    makeTree($source, ['app.json' => 'new', 'src/new.php' => 'new', 'public/index.php' => 'new', 'storage/junk' => 'x', 'added/file' => 'y']);

    $swap = new FileSwap($root, ['.env', 'storage', 'public/storage']);
    $manifest = $swap->swap($source, $rollback);

    expect(file_get_contents($root.'/app.json'))->toBe('new')
        ->and(is_file($root.'/src/old.php'))->toBeFalse()
        ->and(file_get_contents($root.'/src/new.php'))->toBe('new')
        ->and(file_get_contents($root.'/.env'))->toBe('SECRET=1')
        ->and(file_get_contents($root.'/storage/data.txt'))->toBe('keep')
        ->and(is_file($root.'/storage/junk'))->toBeFalse()
        ->and(file_get_contents($root.'/public/storage/a.jpg'))->toBe('img')
        ->and(file_get_contents($root.'/extra.txt'))->toBe('mine')
        ->and($manifest['added'])->toBe(['added'])
        ->and($manifest['nested'])->toBe(['public/storage']);

    $swap->restore($manifest, $rollback);

    expect(file_get_contents($root.'/app.json'))->toBe('old')
        ->and(file_get_contents($root.'/src/old.php'))->toBe('old')
        ->and(is_dir($root.'/added'))->toBeFalse()
        ->and(file_get_contents($root.'/public/index.php'))->toBe('old')
        ->and(file_get_contents($root.'/public/storage/a.jpg'))->toBe('img');

    File::deleteDirectory($source);
    File::deleteDirectory($rollback);
});
