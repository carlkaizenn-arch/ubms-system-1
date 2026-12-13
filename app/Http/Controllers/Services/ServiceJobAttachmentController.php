<?php

namespace App\Http\Controllers\Services;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\ServiceJob;
use App\Models\User;
use App\Services\ServiceJobAttachmentStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ServiceJobAttachmentController extends Controller
{
    public function store(
        Request $request,
        ServiceJob $serviceJob,
        ServiceJobAttachmentStorage $attachmentStorage,
    ): RedirectResponse {
        $this->authorizeJobAccess($serviceJob, $request->user());
        $validated = $request->validate([
            'attachments' => ['required', 'array', 'min:1', 'max:5'],
            'attachments.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,docx', 'extensions:pdf,jpg,jpeg,png,docx', 'max:10240'],
        ]);
        $storedPaths = [];

        try {
            DB::transaction(function () use ($request, $serviceJob, $validated, $attachmentStorage, &$storedPaths): void {
                $job = ServiceJob::query()->lockForUpdate()->findOrFail($serviceJob->id);
                $attachmentStorage->storeMany($job, $validated['attachments'], $request->user(), $storedPaths);

                ActivityLog::query()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'services.attachments_added',
                    'subject_type' => ServiceJob::class,
                    'subject_id' => $job->id,
                    'details' => ['attachment_count' => count($validated['attachments'])],
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            });
        } catch (Throwable $exception) {
            $attachmentStorage->deleteStoredPaths($storedPaths);

            throw $exception;
        }

        return back()->with('status', 'Supporting files uploaded to private storage.');
    }

    public function download(
        Request $request,
        ServiceJob $serviceJob,
        int $attachment,
    ): StreamedResponse {
        $this->authorizeJobAccess($serviceJob, $request->user(), 'services.view');
        $serviceJobAttachment = $serviceJob->attachments()->findOrFail($attachment);
        $disk = (string) config('filesystems.service_attachment_disk', 'local');
        abort_unless(Storage::disk($disk)->exists($serviceJobAttachment->file_path), 404);

        return Storage::disk($disk)->download(
            $serviceJobAttachment->file_path,
            $serviceJobAttachment->original_name,
            ['Content-Type' => $serviceJobAttachment->mime_type],
        );
    }

    private function authorizeJobAccess(ServiceJob $serviceJob, User $user, string $permission = 'services.update'): void
    {
        if ($user->hasPermission($permission) || $user->hasPermission('services.assign')) {
            return;
        }

        abort_unless(
            $serviceJob->assignments()
                ->whereNull('ended_at')
                ->where(function (Builder $query) use ($user): void {
                    $query->where('technician_id', $user->id)
                        ->orWhereHas('employee', fn (Builder $employees) => $employees->where('user_id', $user->id));
                })
                ->exists(),
            403,
        );
    }
}
