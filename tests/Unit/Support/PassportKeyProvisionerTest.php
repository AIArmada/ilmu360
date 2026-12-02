<?php

declare(strict_types=1);

use App\Platform\Auth\PassportKeyProvisioner;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use phpseclib4\Crypt\RSA;
use Tests\TestCase;

pest()->extend(TestCase::class);

it('keeps valid raw passport keys in config', function (): void {
    $sandboxPath = storage_path('framework/testing/passport-raw-'.Str::uuid());
    File::ensureDirectoryExists($sandboxPath);

    $key = RSA::createKey(2048);

    $originalPrivateKey = config('passport.private_key');
    $originalPublicKey = config('passport.public_key');
    $originalKeyPath = Passport::keyPath('oauth-private.key');

    Passport::loadKeysFrom($sandboxPath);
    config()->set('passport.private_key', (string) $key);
    config()->set('passport.public_key', (string) $key->getPublicKey());

    try {
        PassportKeyProvisioner::ensure();

        expect(config('passport.private_key'))->toBe((string) $key)
            ->and(config('passport.public_key'))->toBe((string) $key->getPublicKey())
            ->and(File::exists(Passport::keyPath('oauth-private.key')))->toBeFalse()
            ->and(File::exists(Passport::keyPath('oauth-public.key')))->toBeFalse()
            ->and(app(AuthorizationServer::class))->toBeInstanceOf(AuthorizationServer::class);
    } finally {
        config()->set('passport.private_key', $originalPrivateKey);
        config()->set('passport.public_key', $originalPublicKey);
        Passport::loadKeysFrom(dirname($originalKeyPath));
        File::deleteDirectory($sandboxPath);
    }
});

it('normalizes configured passport key file paths', function (): void {
    $sandboxPath = storage_path('framework/testing/passport-path-'.Str::uuid());
    File::ensureDirectoryExists($sandboxPath);

    $key = RSA::createKey(2048);
    $privatePath = $sandboxPath.'/oauth-private.key';
    $publicPath = $sandboxPath.'/oauth-public.key';

    File::put($privatePath, (string) $key);
    File::put($publicPath, (string) $key->getPublicKey());

    $originalPrivateKey = config('passport.private_key');
    $originalPublicKey = config('passport.public_key');
    $originalKeyPath = Passport::keyPath('oauth-private.key');

    Passport::loadKeysFrom($sandboxPath);
    config()->set('passport.private_key', $privatePath);
    config()->set('passport.public_key', $publicPath);

    try {
        PassportKeyProvisioner::ensure();

        expect(config('passport.private_key'))->toBe((string) $key)
            ->and(config('passport.public_key'))->toBe((string) $key->getPublicKey())
            ->and(app(AuthorizationServer::class))->toBeInstanceOf(AuthorizationServer::class);
    } finally {
        config()->set('passport.private_key', $originalPrivateKey);
        config()->set('passport.public_key', $originalPublicKey);
        Passport::loadKeysFrom(dirname($originalKeyPath));
        File::deleteDirectory($sandboxPath);
    }
});

it('generates passport keys when none exist', function (): void {
    $sandboxPath = storage_path('framework/testing/passport-generate-'.Str::uuid());
    File::ensureDirectoryExists($sandboxPath);

    $originalPrivateKey = config('passport.private_key');
    $originalPublicKey = config('passport.public_key');
    $originalKeyPath = Passport::keyPath('oauth-private.key');

    Passport::loadKeysFrom($sandboxPath);
    config()->set('passport.private_key');
    config()->set('passport.public_key');

    try {
        PassportKeyProvisioner::ensure();

        expect(File::exists(Passport::keyPath('oauth-private.key')))->toBeTrue()
            ->and(File::exists(Passport::keyPath('oauth-public.key')))->toBeTrue()
            ->and(config('passport.private_key'))->toContain('BEGIN PRIVATE KEY')
            ->and(config('passport.public_key'))->toContain('BEGIN PUBLIC KEY')
            ->and(app(AuthorizationServer::class))->toBeInstanceOf(AuthorizationServer::class);
    } finally {
        config()->set('passport.private_key', $originalPrivateKey);
        config()->set('passport.public_key', $originalPublicKey);
        Passport::loadKeysFrom(dirname($originalKeyPath));
        File::deleteDirectory($sandboxPath);
    }
});

it('refuses to generate missing or mismatched passport keys outside local and testing', function (): void {
    $sandboxPath = storage_path('framework/testing/passport-production-'.Str::uuid());
    File::ensureDirectoryExists($sandboxPath);

    $originalPrivateKey = config('passport.private_key');
    $originalPublicKey = config('passport.public_key');
    $originalKeyPath = Passport::keyPath('oauth-private.key');
    $originalEnvironment = app()->environment();

    Passport::loadKeysFrom($sandboxPath);
    app()->instance('env', 'production');

    try {
        config()->set('passport.private_key');
        config()->set('passport.public_key');

        expect(fn () => PassportKeyProvisioner::ensure())->toThrow(RuntimeException::class);

        $first = RSA::createKey(2048);
        $second = RSA::createKey(2048);

        config()->set('passport.private_key', (string) $first);
        config()->set('passport.public_key', (string) $second->getPublicKey());

        expect(fn () => PassportKeyProvisioner::ensure())->toThrow(RuntimeException::class)
            ->and(File::exists(Passport::keyPath('oauth-private.key')))->toBeFalse()
            ->and(File::exists(Passport::keyPath('oauth-public.key')))->toBeFalse();
    } finally {
        app()->instance('env', $originalEnvironment);
        config()->set('passport.private_key', $originalPrivateKey);
        config()->set('passport.public_key', $originalPublicKey);
        Passport::loadKeysFrom(dirname($originalKeyPath));
        File::deleteDirectory($sandboxPath);
    }
});

it('does not silently replace explicitly configured invalid passport keys with default files', function (): void {
    $sandboxPath = storage_path('framework/testing/passport-invalid-config-'.Str::uuid());
    File::ensureDirectoryExists($sandboxPath);

    $originalPrivateKey = config('passport.private_key');
    $originalPublicKey = config('passport.public_key');
    $originalKeyPath = Passport::keyPath('oauth-private.key');
    $key = RSA::createKey(2048);

    Passport::loadKeysFrom($sandboxPath);
    File::put(Passport::keyPath('oauth-private.key'), (string) $key);
    File::put(Passport::keyPath('oauth-public.key'), (string) $key->getPublicKey());

    try {
        config()->set('passport.private_key', 'invalid-key');
        config()->set('passport.public_key', (string) $key->getPublicKey());

        expect(fn () => PassportKeyProvisioner::ensure())->toThrow(RuntimeException::class, 'explicitly configured Passport RSA key pair')
            ->and(config('passport.private_key'))->toBe('invalid-key')
            ->and(File::get(Passport::keyPath('oauth-private.key')))->toBe((string) $key);

        config()->set('passport.private_key', null);
        config()->set('passport.public_key', null);

        PassportKeyProvisioner::ensure();

        expect(config('passport.private_key'))->toBe((string) $key);
    } finally {
        config()->set('passport.private_key', $originalPrivateKey);
        config()->set('passport.public_key', $originalPublicKey);
        Passport::loadKeysFrom(dirname($originalKeyPath));
        File::deleteDirectory($sandboxPath);
    }
});
