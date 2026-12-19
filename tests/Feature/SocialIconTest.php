<?php

declare(strict_types=1);

use App\Platform\Media\SocialIcon;

it('always builds the bundled public url even when a bucket is configured', function () {
    config([
        'filesystems.disks.s3.key' => 'test-key',
        'filesystems.disks.s3.secret' => 'test-secret',
        'filesystems.disks.s3.bucket' => 'ilmu360',
        'filesystems.disks.s3.region' => 'ap-southeast-5',
        'filesystems.disks.s3.url' => null,
        'filesystems.disks.s3.endpoint' => null,
        'filesystems.disks.s3.use_path_style_endpoint' => false,
    ]);

    expect(SocialIcon::url('whatsapp.svg'))
        ->toBe(asset('images/social-media-icons/whatsapp.svg'));
});

it('builds the bundled public url when no bucket is configured', function () {
    config(['filesystems.disks.s3.bucket' => '']);

    expect(SocialIcon::url('whatsapp.svg'))
        ->toBe(asset('images/social-media-icons/whatsapp.svg'));
});

it('ships the bundled icons under public_path', function () {
    foreach (['whatsapp.svg', 'telegram.svg', 'facebook.svg', 'threads.svg', 'link.svg'] as $file) {
        expect(public_path('images/social-media-icons/'.$file))->toBeFile();
    }
});
