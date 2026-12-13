<?php

namespace App\Services;

use App\Models\ServiceJob;
use App\Models\ServiceJobAttachment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ServiceJobAttachmentStorage
{
    /**
     * @param  list<UploadedFile>  $files
     * @param  list<string>  $storedPaths
     */
    public function storeMany(ServiceJob $serviceJob, array $files, User $user, array &$storedPaths): void
    {
        foreach ($files as $file) {
            $path = $file->store('service-job-attachments/'.$serviceJob->id, $this->disk());

            if ($path === false) {
                throw new RuntimeException('Unable to store a service-job attachment.');
            }

            $storedPaths[] = $path;
            ServiceJobAttachment::query()->create([
                'service_job_id' => $serviceJob->id,
                'original_name' => $this->originalName($file),
                'file_path' => $path,
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'size_bytes' => $file->getSize(),
                'uploaded_by' => $user->id,
                'uploaded_at' => now(),
            ]);
        }
    }

    /**
     * @param  list<string>  $paths
     */
    public function deleteStoredPaths(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if (! Storage::disk($this->disk())->delete($path)) {
                    Log::warning('A temporary service-job attachment could not be removed from private storage.', [
                        'path' => $path,
                    ]);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function disk(): string
    {
        return (string) config('filesystems.service_attachment_disk', 'local');
    }

    private function originalName(UploadedFile $file): string
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? $name);
        $name = Str::limit($name, 255, '');

        return $name !== '' ? $name : 'service-attachment';
    }
}
