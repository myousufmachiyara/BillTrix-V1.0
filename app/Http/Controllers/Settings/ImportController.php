<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Imports\Importer;
use App\Imports\ImportRegistry;
use App\Services\SpreadsheetService;
use App\Support\Audit;
use App\Support\Books;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Import Center: move a business in from Excel, one sheet per module.
 * Upload → BillTrix checks every row (a full trial run) → preview → import. Nothing is saved until the whole file is clean.
 */
class ImportController extends Controller
{
    private const MAX_ROWS = 10000;

    public function index(): View
    {
        abort_unless(collect(ImportRegistry::all())->contains(fn (Importer $i) => auth()->user()->can($i->permission())), 403);

        return view('settings.imports.index', ['steps' => ImportRegistry::steps()]);
    }

    public function show(string $importType): View
    {
        $importer = $this->importer($importType);

        return view('settings.imports.show', [
            'importer' => $importer,
            'check' => session("import.{$importer->key()}"),
            'defaultDate' => now()->toDateString(),
            'closed' => Books::closedThrough(),
        ]);
    }

    public function template(string $importType, SpreadsheetService $sheets): StreamedResponse
    {
        $importer = $this->importer($importType);
        $cols = $importer->columns();

        $instructions = [[__($importer->title())], [__($importer->description())], [],
            [__('How to fill it')],
            [__('1. Fill the Data sheet: one row per record, starting on row 2. Keep the headings as they are.')],
            [__('2. Columns marked * are required. Text cases do not matter.')],
            [__('3. Upload the file in BillTrix → Import Center. It is checked first and shows every problem; nothing is saved until the whole file is clean.')]];
        foreach ($importer->notes() as $n) {
            $instructions[] = ['• '.__($n)];
        }
        $instructions[] = [];
        $instructions[] = [__('Column'), __('Required'), __('What to put'), __('Example')];
        $head = count($instructions);
        foreach ($cols as $c) {
            $instructions[] = [$c[0], $c[1] ? __('Yes') : '', __($c[2] ?? ''), $c[3] ?? ''];
        }
        $instructions[] = [];
        $instructions[] = [__('Example rows')];
        $exampleHead = count($instructions) + 1;
        $instructions[] = $importer->headings();
        foreach ($importer->examples() as $row) {
            $instructions[] = $row;
        }

        $sheetsDef = [
            ['title' => 'Data', 'rows' => [$importer->headings()], 'bold' => [1], 'freeze' => 'A2',
                'text_columns' => $this->textColumns($importer)],
            ['title' => 'Instructions', 'rows' => $instructions, 'bold' => [1, 4, $head, $exampleHead], 'widths' => [1 => 24, 2 => 10, 3 => 60, 4 => 24]],
        ];
        if ($lists = array_filter($importer->lists())) {
            $max = max(array_map('count', $lists));
            $rows = [array_map(fn ($h) => __($h), array_keys($lists))];
            for ($i = 0; $i < $max; $i++) {
                $rows[] = array_map(fn ($values) => $values[$i] ?? '', array_values($lists));
            }
            $sheetsDef[] = ['title' => 'Valid values', 'rows' => $rows, 'bold' => [1]];
        }

        return $sheets->workbook('billtrix-'.$importer->key().'-template', $sheetsDef);
    }

    public function check(Request $request, string $importType, SpreadsheetService $sheets): RedirectResponse
    {
        $importer = $this->importer($importType);
        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:xlsx,xls,csv,txt'],
            'date' => [$importer->needsDate() ? 'required' : 'nullable', 'date', 'before_or_equal:today'],
        ]);

        $this->longRunning();
        $file = $request->file('file');
        $token = Str::random(32);
        $path = $this->dir().'/'.$token.'.'.strtolower($file->getClientOriginalExtension() ?: 'xlsx');
        Storage::disk('local')->putFileAs($this->dir(), $file, basename($path));

        $rows = $this->rows($sheets, $path);
        if (is_string($rows)) {
            Storage::disk('local')->delete($path);

            return redirect()->route('imports.show', $importer->key())->with('error', $rows);
        }

        $options = ['date' => $importer->needsDate() ? $request->input('date') : null];
        $result = $importer->run($rows, commit: false, options: $options);
        $this->forget($importer);
        session(["import.{$importer->key()}" => ['token' => $token, 'path' => $path, 'name' => $file->getClientOriginalName(), 'options' => $options, 'result' => $result]]);

        return redirect()->route('imports.show', $importer->key());
    }

    public function run(Request $request, string $importType, SpreadsheetService $sheets): RedirectResponse
    {
        $importer = $this->importer($importType);
        $check = session("import.{$importer->key()}");
        abort_unless($check && hash_equals($check['token'], (string) $request->input('token')) && $check['result']['ok'], 404);
        abort_unless(Storage::disk('local')->exists($check['path']), 410);
        $this->longRunning();

        $rows = $this->rows($sheets, $check['path']);
        $result = is_string($rows) ? ['ok' => false, 'errors' => [0 => [$rows]]] : $importer->run($rows, commit: true, options: $check['options']);
        if (! $result['ok']) {
            // Something changed since the check (another user, a closed day …): show the new problems.
            session(["import.{$importer->key()}" => ['result' => $result] + $check]);

            return redirect()->route('imports.show', $importer->key())->with('error', __('The file no longer imports cleanly. Nothing was saved.'));
        }
        $this->forget($importer);
        Audit::event('imported', null, ['import' => $importer->key(), 'file' => $check['name'], 'rows' => $result['rows'], 'created' => $result['created'], 'updated' => $result['updated'], 'date' => $check['options']['date'] ?? null]);

        return redirect()->route('imports.show', $importer->key())->with('success', __('Imported :file: :n new, :m updated.', ['file' => $check['name'], 'n' => $result['created'], 'm' => $result['updated']]));
    }

    public function discard(string $importType): RedirectResponse
    {
        $this->forget($this->importer($importType));

        return redirect()->route('imports.show', $importType);
    }

    private function importer(string $key): Importer
    {
        $importer = ImportRegistry::get($key);
        $this->allow($importer->permission());
        $feature = $importer->feature();
        if ($feature && ! Tenant::business()->feature($feature)) {
            abort(Tenant::business()->planAllows($feature) ? 404 : 403, Tenant::business()->planAllows($feature) ? '' : __('This is part of the :plan plan. Contact BillTrix to upgrade.', ['plan' => Tenant::business()->planLabel(Tenant::business()::planFor($feature))]));
        }

        return $importer;
    }

    /** @return array|string rows, or an error message */
    private function rows(SpreadsheetService $sheets, string $path): array|string
    {
        try {
            $rows = $sheets->read(Storage::disk('local')->path($path));
        } catch (\Throwable $e) {
            report($e);

            return __('This file could not be read. Save it as .xlsx or .csv and try again.');
        }
        if (! $rows) {
            return __('The file has no data rows.');
        }
        $max = config('billtrix.demo.enabled') ? (int) config('billtrix.demo.import_rows', 300) : self::MAX_ROWS;
        if (count($rows) > $max) {
            return __('Please import at most :n rows at a time.', ['n' => number_format($max)]);
        }

        return $rows;
    }

    private function forget(Importer $importer): void
    {
        if ($old = session("import.{$importer->key()}")) {
            if (isset($old['path'])) {
                Storage::disk('local')->delete($old['path']);
            }
            session()->forget("import.{$importer->key()}");
        }
    }

    /** Big files (thousands of rows) can take a few minutes on shared hosting. */
    private function longRunning(): void
    {
        @set_time_limit(600);
        ignore_user_abort(true);
    }

    private function dir(): string
    {
        return 'imports/'.Tenant::idOrFail();
    }

    /** Code columns are formatted as text so Excel keeps leading zeros and long barcodes. */
    private function textColumns(Importer $importer): array
    {
        $out = [];
        foreach ($importer->keys() as $i => $key) {
            if (preg_match('/(sku|barcode|code|bill_no|invoice_no|phone|cnic|ntn|batch_no)$/', $key)) {
                $out[] = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            }
        }

        return $out;
    }
}
