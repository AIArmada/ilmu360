<?php

declare(strict_types=1);

namespace App\Features\Membership\EntryPoints\Http;

use App\Features\Membership\Models\MembershipApplication;
use App\Features\Membership\Policies\MembershipApplicationPolicy;
use App\Models\User;
use App\Platform\Media\MediaEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MembershipEvidenceController
{
    public function __invoke(Request $request, string $applicationId, string $mediaId): StreamedResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && Str::isUuid($applicationId) && MediaEvidence::isValidMediaId($mediaId), 404);

        $application = MembershipApplication::query()->withoutOwnerScope()->findOrFail($applicationId);
        abort_unless(app(MembershipApplicationPolicy::class)->downloadEvidence($actor, $application), 404);

        $media = $application->media()->whereKey($mediaId)->where('collection_name', MediaEvidence::COLLECTION)->firstOrFail();
        abort_unless($media->disk === MediaEvidence::PRIVATE_DISK, 404);

        $disk = Storage::disk(MediaEvidence::PRIVATE_DISK);
        $path = $media->getPathRelativeToRoot();
        $isImage = str_starts_with((string) $media->mime_type, 'image/');
        $isPdf = $media->mime_type === 'application/pdf';
        $preview = $request->boolean('preview') && ($isImage || $isPdf);

        if ($preview && $isImage && (! $request->boolean('full')) && $media->conversions_disk === MediaEvidence::PRIVATE_DISK && $media->hasGeneratedConversion(MediaEvidence::THUMB_CONVERSION)) {
            $path = $media->getPathRelativeToRoot(MediaEvidence::THUMB_CONVERSION);
        }

        abort_unless($disk->exists($path), 404);
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

        return $preview ? $disk->response($path, $media->file_name, $headers) : $disk->download($path, $media->file_name, $headers);
    }
}
