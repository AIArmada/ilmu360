<?php

declare(strict_types=1);

it('materializes independent generated uploads without changing encoded image bytes', function (string $extension, string $mime): void {
    $first = fakeGeneratedImageUpload('first.'.$extension, 32, 24);
    $second = fakeGeneratedImageUpload('second.'.$extension, 32, 24);

    $firstPath = $first->getPathname();
    $secondPath = $second->getPathname();

    expect($first)->not->toBe($second)
        ->and($firstPath)->not->toBe($secondPath)
        ->and($first->getClientOriginalName())->toBe('first.'.$extension)
        ->and($second->getClientOriginalName())->toBe('second.'.$extension)
        ->and($second->getClientMimeType())->toBe($mime)
        ->and(file_get_contents($firstPath))->toBe(file_get_contents($secondPath))
        ->and(getimagesize($secondPath))->toMatchArray([0 => 32, 1 => 24, 'mime' => $mime]);

    expect(unlink($firstPath))->toBeTrue()
        ->and(is_file($secondPath))->toBeTrue();

    $third = fakeGeneratedImageUpload('third.'.$extension, 32, 24);

    expect($third->getPathname())->not->toBe($secondPath)
        ->and(file_get_contents($third->getPathname()))->toBe(file_get_contents($secondPath));
})->with([
    'png' => ['png', 'image/png'],
    'jpeg' => ['jpg', 'image/jpeg'],
    'gif' => ['gif', 'image/gif'],
]);
