<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\BackupService;
use App\Services\RestoreService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Support\Audit;
use App\Support\Tenant;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BackupController extends Controller
{
    public function index(BackupService $backups): View
    {
        $this->allow('backups.download');

        $points = auth()->user()->can('backups.restore')
            ? collect(Storage::disk('local')->files('restore-points/'.Tenant::idOrFail()))
                ->map(fn ($f) => ['name' => basename($f), 'size' => Storage::disk('local')->size($f), 'at' => \Illuminate\Support\Carbon::createFromTimestamp(Storage::disk('local')->lastModified($f))])
                ->sortByDesc('at')->take(10)->values()
            : collect();

        return view('settings.backup', ['server' => array_slice($backups->list(), 0, 10), 'points' => $points]);
    }

    /** Everything this business owns, as a zip of JSON files. */
    public function download(BackupService $backups): BinaryFileResponse
    {
        $this->allow('backups.download');
        $file = $backups->exportBusiness();
        Audit::event('exported', null, ['report' => 'full data export']);

        return response()->download($file, Str::slug(Tenant::business()->name).'-data-'.now()->format('Y-m-d').'.zip')->deleteFileAfterSend();
    }

    /** Step 1: upload a backup zip; it is checked and summarised before anything changes. */
    public function upload(Request $request, RestoreService $restore): RedirectResponse
    {
        $this->allow('backups.restore');
        $request->validate(['backup' => ['required', 'file', 'mimes:zip', 'max:102400']]);
        $token = Str::random(32);
        $path = $request->file('backup')->storeAs('restore-uploads/'.Tenant::idOrFail(), $token.'.zip', 'local');

        try {
            $restore->inspect(Storage::disk('local')->path($path));
        } catch (ValidationException $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        return redirect()->route('settings.backup.restore', $token);
    }

    /** Step 2: what the backup holds, and the confirmation form. */
    public function confirm(string $token, RestoreService $restore): View
    {
        $this->allow('backups.restore');

        return view('settings.restore', ['token' => $token, 'summary' => $restore->inspect($this->uploaded($token))]);
    }

    /** Step 3: type the business name and password; current data is saved first, then replaced. */
    public function restore(Request $request, string $token, RestoreService $restore): RedirectResponse
    {
        $this->allow('backups.restore');
        $file = $this->uploaded($token);
        $business = Tenant::business();
        $request->validate([
            'business_name' => ['required', 'string', function ($attr, $value, $fail) use ($business) {
                if (mb_strtolower(trim($value)) !== mb_strtolower(trim($business->name))) {
                    $fail(__('Type the business name exactly: :name', ['name' => $business->name]));
                }
            }],
            'password' => ['required', 'current_password'],
        ]);

        $summary = $restore->inspect($file);
        $point = $restore->restorePoint();
        $counts = $restore->restore($file);
        Storage::disk('local')->delete('restore-uploads/'.Tenant::idOrFail().'/'.$token.'.zip');
        Audit::event('restored', $business, ['backup_of' => $summary['created_at'], 'restore_point' => basename($point), 'rows' => $counts]);

        return redirect()->route('settings.backup')->with('success', __('Data restored from the backup of :date. A copy of the data from before the restore was saved (:file).', [
            'date' => $summary['created_at'] ? \Illuminate\Support\Carbon::parse($summary['created_at'])->format('d M Y H:i') : '—', 'file' => basename($point),
        ]));
    }

    /** Download a copy saved before a restore (to undo it: upload this file and restore it). */
    public function point(string $name): StreamedResponse
    {
        $this->allow('backups.restore');
        abort_unless(preg_match('/^before-restore-\d{8}-\d{6}\.zip$/', $name), 404);
        $path = 'restore-points/'.Tenant::idOrFail().'/'.$name;
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, Str::slug(Tenant::business()->name).'-'.$name);
    }

    private function uploaded(string $token): string
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{32}$/', $token), 404);
        $path = 'restore-uploads/'.Tenant::idOrFail().'/'.$token.'.zip';
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->path($path);
    }
}
