<?php

namespace App\Imports;

use App\Support\Books;
use App\Support\Importing;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One spreadsheet import (accounts, products, opening stock …).
 *
 * A file is always run in full inside a transaction. A trial run is rolled back and shows what would happen;
 * the real run commits only when every row is clean, so a file is imported completely or not at all.
 */
abstract class Importer
{
    /** Row number => messages */
    protected array $errors = [];

    protected array $counts = ['created' => 0, 'updated' => 0];

    /** Things the import will do besides creating/updating its own records ("New supplier: …"). */
    protected array $notes = [];

    protected array $options = [];

    abstract public function key(): string;

    abstract public function title(): string;

    /** Permission needed, e.g. imports.products. */
    abstract public function permission(): string;

    /**
     * @return array<int, array{0:string,1:bool,2?:string,3?:mixed}> [heading, required, help, example]
     */
    abstract public function columns(): array;

    /** Saves the rows. Wrap each record (or group of rows) in $this->each(). */
    abstract protected function import(array $rows): void;

    /** One line about what this sheet is for. */
    public function description(): string
    {
        return '';
    }

    /** Extra rules shown on the page and in the Instructions sheet. */
    public function notes(): array
    {
        return [];
    }

    /** Feature switch the import needs, if any. */
    public function feature(): ?string
    {
        return null;
    }

    /** Lists for the "Valid values" sheet: heading => values. */
    public function lists(): array
    {
        return [];
    }

    /** Example rows (by column order). Defaults to the column examples. */
    public function examples(): array
    {
        return [array_map(fn ($c) => $c[3] ?? '', $this->columns())];
    }

    /** True when the import posts entries on a date chosen on the upload form. */
    public function needsDate(): bool
    {
        return false;
    }

    /** How many records of this kind exist now (for the setup checklist). */
    public function existing(): ?int
    {
        return null;
    }

    public function headings(): array
    {
        return array_map(fn ($c) => $c[0].($c[1] ? '*' : ''), $this->columns());
    }

    public function keys(): array
    {
        return array_map(fn ($c) => Importing::key($c[0]), $this->columns());
    }

    public function available(): bool
    {
        $feature = $this->feature();

        return ! $feature || Tenant::business()->feature($feature);
    }

    /**
     * @param  array<int, array>  $rows  spreadsheet row number => [key => value]
     * @return array{ok:bool, errors:array, created:int, updated:int, notes:array, rows:int}
     */
    public function run(array $rows, bool $commit, array $options = []): array
    {
        $this->errors = [];
        $this->counts = ['created' => 0, 'updated' => 0];
        $this->notes = [];
        $this->options = $options;

        $missing = array_diff(array_map(fn ($c) => Importing::key($c[0]), array_filter($this->columns(), fn ($c) => $c[1])), array_keys(reset($rows) ?: []));
        if ($missing) {
            return $this->result(false, [1 => [__('These required columns are missing: :c. Use the template.', ['c' => implode(', ', array_map(fn ($k) => $this->headingFor($k), $missing))])]], count($rows));
        }
        if (! empty($this->options['date'])) {
            try {
                Books::check($this->options['date']);
            } catch (ValidationException $e) {
                return $this->result(false, [0 => $e->validator->errors()->all()], count($rows));
            }
        }

        DB::beginTransaction();
        try {
            Importing::during(fn () => $this->import($rows));
        } catch (\Throwable $e) {
            DB::rollBack();
            if ($e instanceof ValidationException) {
                $this->errors[0] = array_merge($this->errors[0] ?? [], $e->validator->errors()->all());

                return $this->result(false, $this->errors, count($rows));
            }
            throw $e;
        }
        $ok = ! $this->errors;
        $commit && $ok ? DB::commit() : DB::rollBack();

        return $this->result($ok, $this->errors, count($rows));
    }

    /** Runs one record; a problem becomes an error on its row(s) and the rest carry on being checked. */
    protected function each(int|array $lines, callable $callback): mixed
    {
        $lines = (array) $lines;
        try {
            return DB::transaction($callback);
        } catch (ValidationException $e) {
            $this->fail($lines, $e->validator->errors()->all());
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->fail($lines, [__('Something this row points to could not be found.')]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            $this->fail($lines, [$e->getMessage() ?: __('Not allowed.')]);
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
            $this->fail($lines, [__('Could not be saved (:m).', ['m' => str($e->getMessage())->before(' (Connection')->limit(120)])]);
        }

        return null;
    }

    protected function fail(int|array $lines, string|array $messages): void
    {
        foreach ((array) $lines as $line) {
            $this->errors[$line] = array_values(array_unique(array_merge($this->errors[$line] ?? [], (array) $messages)));
        }
    }

    protected function created(int $n = 1): void
    {
        $this->counts['created'] += $n;
    }

    protected function updated(int $n = 1): void
    {
        $this->counts['updated'] += $n;
    }

    protected function note(string $text): void
    {
        $this->notes[$text] = $text;
    }

    protected function date(): string
    {
        return $this->options['date'] ?? now()->toDateString();
    }

    protected function headingFor(string $key): string
    {
        foreach ($this->columns() as $c) {
            if (Importing::key($c[0]) === $key) {
                return $c[0];
            }
        }

        return $key;
    }

    /** Required-ness check with a friendly message. */
    protected function required(array $r, string ...$keys): array
    {
        $msgs = [];
        foreach ($keys as $k) {
            if (! isset($r[$k]) || trim((string) $r[$k]) === '') {
                $msgs[] = __(':c is required.', ['c' => __($this->headingFor($k))]);
            }
        }

        return $msgs;
    }

    private function result(bool $ok, array $errors, int $rows): array
    {
        ksort($errors);

        return ['ok' => $ok, 'errors' => $errors, 'created' => $this->counts['created'], 'updated' => $this->counts['updated'], 'notes' => array_values($this->notes), 'rows' => $rows];
    }
}
