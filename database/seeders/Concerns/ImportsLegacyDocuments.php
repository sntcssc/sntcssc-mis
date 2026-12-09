<?php

namespace Database\Seeders\Concerns;

use App\Models\StudentDocument;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

trait ImportsLegacyDocuments
{
    /**
     * Copy a local legacy file into public storage under student_documents/{user_id}/
     * and set User.avatar if the document is a photo and user has no avatar yet.
     */
    protected function importLocalStudentDocument(
        User $user,
        string $docType,
        string $sourceFullPath,
        ?string $originalName = null,
        ?string $verifiedAt = null,
        ?string $uploadedAt = null,
        bool $verified = false,
        ?int $adminId = null
    ): bool {
        if (! is_file($sourceFullPath)) {
            return false;
        }

        $docType = $this->normalizeDocType($docType);
        if ($this->isExcludedPaymentDoc($docType, $sourceFullPath)) {
            return false;
        }

        $bytes = @file_get_contents($sourceFullPath);
        if ($bytes === false || $bytes === '') {
            return false;
        }

        $ext = strtolower(pathinfo($sourceFullPath, PATHINFO_EXTENSION) ?: 'bin');
        $safeBase = Str::slug(pathinfo($originalName ?: basename($sourceFullPath), PATHINFO_FILENAME)) ?: $docType;
        $destRel = "student_documents/{$user->id}/{$docType}_{$safeBase}.{$ext}";

        if (! Storage::disk('public')->exists($destRel)) {
            Storage::disk('public')->put($destRel, $bytes);
        }

        if ($docType === 'photo' && empty($user->avatar) && in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            $avatarRel = "avatars/student_{$user->id}.{$ext}";
            if (! Storage::disk('public')->exists($avatarRel)) {
                Storage::disk('public')->put($avatarRel, $bytes);
            }
            $user->updateQuietly(['avatar' => $avatarRel]);
        }

        StudentDocument::updateOrCreate(
            ['user_id' => $user->id, 'type' => $docType],
            [
                'file_path' => $destRel,
                'file_name' => $originalName ?: basename($destRel),
                'file_hash' => sha1($bytes),
                'is_active' => true,
                'verified' => $verified,
                'verified_by' => $verified ? $adminId : null,
                'verified_at' => $verifiedAt ?: null,
                'uploaded_at' => $uploadedAt ?: now(),
            ]
        );

        return true;
    }

    /**
     * Download a Google Drive file (by URL or ID) into public storage under student_documents/{user_id}/.
     * Falls back to saving file_url if download fails or file already exists locally.
     */
    protected function importGoogleDriveDocument(
        User $user,
        string $docType,
        string $driveUrl,
        string $tag = 'drive'
    ): bool {
        $driveUrl = trim($driveUrl);
        if ($driveUrl === '' || $driveUrl === '0' || ! str_starts_with($driveUrl, 'http')) {
            return false;
        }

        $docType = $this->normalizeDocType($docType);
        if ($this->isExcludedPaymentDoc($docType, $driveUrl)) {
            return false;
        }

        // Skip if already downloaded locally for this user & docType
        $existing = StudentDocument::where('user_id', $user->id)->where('type', $docType)->first();
        if ($existing && ! empty($existing->file_path) && Storage::disk('public')->exists($existing->file_path)) {
            if ($docType === 'photo' && empty($user->avatar)) {
                $ext = strtolower(pathinfo($existing->file_path, PATHINFO_EXTENSION) ?: 'jpg');
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                    $avatarRel = "avatars/student_{$user->id}.{$ext}";
                    if (! Storage::disk('public')->exists($avatarRel)) {
                        Storage::disk('public')->put($avatarRel, Storage::disk('public')->get($existing->file_path));
                    }
                    $user->updateQuietly(['avatar' => $avatarRel]);
                }
            }

            return true;
        }

        $fileId = null;
        if (preg_match('/[?&]id=([a-zA-Z0-9_-]+)/', $driveUrl, $m) || preg_match('#/d/([a-zA-Z0-9_-]+)#', $driveUrl, $m)) {
            $fileId = $m[1];
        }

        $destRel = null;
        $hash = null;
        $ext = 'jpg';

        if ($fileId) {
            $dlUrl = "https://drive.google.com/uc?export=download&id={$fileId}";
            $ctx = stream_context_create([
                'http' => [
                    'timeout' => 15,
                    'follow_location' => 1,
                    'header' => "User-Agent: Mozilla/5.0\r\n",
                ],
            ]);
            $bytes = @file_get_contents($dlUrl, false, $ctx);
            if ($bytes !== false && strlen($bytes) > 100 && ! str_starts_with(ltrim($bytes), '<')) {
                $finfo = new \finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->buffer($bytes) ?: '';
                $ext = match ($mime) {
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    'image/gif' => 'gif',
                    'application/pdf' => 'pdf',
                    default => 'jpg',
                };

                $destRel = "student_documents/{$user->id}/{$docType}_{$tag}_{$fileId}.{$ext}";
                Storage::disk('public')->put($destRel, $bytes);
                $hash = sha1($bytes);

                if ($docType === 'photo' && empty($user->avatar) && $ext !== 'pdf') {
                    $avatarRel = "avatars/student_{$user->id}.{$ext}";
                    Storage::disk('public')->put($avatarRel, $bytes);
                    $user->updateQuietly(['avatar' => $avatarRel]);
                }
            }
        }

        StudentDocument::updateOrCreate(
            ['user_id' => $user->id, 'type' => $docType],
            [
                'file_path' => $destRel,
                'file_url' => Str::limit($driveUrl, 500, ''),
                'file_name' => $destRel ? basename($destRel) : "{$docType}_{$tag}",
                'file_hash' => $hash,
                'is_active' => true,
                'uploaded_at' => now(),
            ]
        );

        return $destRel !== null;
    }

    protected function normalizeDocType(string $raw): string
    {
        $key = strtolower(trim($raw));
        $key = str_replace([' ', '(', ')'], ['_', '', ''], $key);

        return match ($key) {
            'photo', 'photograph', 'candidate_photo' => 'photo',
            'signature', 'sign' => 'signature',
            'category_cert', 'category_certificate', 'attach_caste', 'caste_certificate' => 'caste_certificate',
            'pwbd_cert', 'pwbd_certificate', 'pwbd_certificate_attachment' => 'pwbd_certificate',
            'identity_document', 'voter_id', 'id_proof' => 'id_proof',
            'secondary_10th_admit_card', 'secondary_admit', 'secondary_admit_attachement' => 'secondary_admit',
            'upsc_prelims_admit_card' => 'upsc_prelims_admit',
            'upsc_mains_admit_card' => 'upsc_mains_admit',
            'upsc_dafmains', 'upsc_daf_mains' => 'upsc_daf_mains',
            'upsc_daf_1' => 'upsc_daf_1',
            'upsc_daf_2' => 'upsc_daf_2',
            'others_documents', 'other_documents' => 'other_document',
            default => Str::limit($key, 50, ''),
        };
    }

    protected function isExcludedPaymentDoc(string $docType, string $pathOrUrl): bool
    {
        $haystack = strtolower($docType.' '.$pathOrUrl);

        return str_contains($haystack, 'payment_ss')
            || str_contains($haystack, 'payment_screenshot')
            || str_contains($haystack, 'payment_slip')
            || str_contains($haystack, 'fee_deposit')
            || str_contains($haystack, 'payment_receipt');
    }

    protected function connectLegacyDb(string $database): ?\PDO
    {
        try {
            $host = env('DB_HOST', '127.0.0.1');
            $port = env('DB_PORT', '3306');
            $user = env('DB_USERNAME', 'root');
            $pass = env('DB_PASSWORD', '');

            return new \PDO(
                "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
                $user,
                $pass,
                [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                ]
            );
        } catch (\Throwable) {
            return null;
        }
    }
}
