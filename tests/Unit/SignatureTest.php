<?php

use Digitalku\Modules\Updater\Signature;

it('signs and verifies a checksum', function () {
    $keys = Signature::keypair();
    $hash = hash('sha256', 'release');
    $sig = Signature::sign($hash, $keys['secret']);

    expect(Signature::verify($hash, $sig, $keys['public']))->toBeTrue()
        ->and(Signature::verify(strtoupper($hash), $sig, $keys['public']))->toBeTrue()
        ->and(Signature::verify(hash('sha256', 'other'), $sig, $keys['public']))->toBeFalse()
        ->and(Signature::verify($hash, $sig, Signature::keypair()['public']))->toBeFalse()
        ->and(Signature::verify($hash, 'not-base64!', $keys['public']))->toBeFalse()
        ->and(Signature::verify($hash, $sig, ''))->toBeFalse();
});
