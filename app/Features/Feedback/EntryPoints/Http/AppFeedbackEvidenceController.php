<?php

declare(strict_types=1);

namespace App\Features\Feedback\EntryPoints\Http;

use App\Features\Feedback\Models\AppFeedback;
use App\Platform\Media\MediaEvidence;
use App\Shared\Auth\AccountActor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AppFeedbackEvidenceController
{
    public function __invoke(Request $request, AppFeedback $feedback, string $mediaId): StreamedResponse
    {
        $user = auth()->user();

        abort_unless(
            $user instanceof AccountActor
                && ($feedback->reporter_id === $user->actorId() || $user->hasGlobalAdminAccess()),
            404,
        );

        Gate::authorize('downloadEvidence', $feedback);

        abort_unless(MediaEvidence::isValidMediaId($mediaId), 404);

        $media = $feedback->media()
            ->whereKey($mediaId)
            ->where('collection_name', MediaEvidence::COLLECTION)
            ->firstOrFail();

        abort_unless($media->disk === MediaEvidence::PRIVATE_DISK, 404);

        $disk = Storage::disk(MediaEvidence::PRIVATE_DISK);
        $original = $media->getPathRelativeToRoot();

        if ($request->boolean('preview') && str_starts_with((string) $media->mime_type, 'image/')) {
            $path = $media->conversions_disk === MediaEvidence::PRIVATE_DISK && $media->hasGeneratedConversion(MediaEvidence::THUMB_CONVERSION)
                ? $media->getPathRelativeToRoot(MediaEvidence::THUMB_CONVERSION)
                : $original;

            abort_unless($disk->exists($path), 404);

            return $disk->response(
                $path,
                $media->file_name,
                [
                    'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ],
            );
        }

        abort_unless($disk->exists($original), 404);

        return $disk->download(
            $original,
            $media->file_name,
            [
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
