<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\RepairRequest;
use App\Services\FormatService;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class RepairController extends BaseController
{
    public function __construct(private FormatService $formatService)
    {
    }

    public function index(): View
    {
        $tables = $this->getAllTables()->map(function (array $row) {
            /** @var array{TABLE_NAME: string, DATA_LENGTH: int, INDEX_LENGTH: int, DATA_FREE: int} $row */
            return [
                'name' => $row['TABLE_NAME'],
                'data' => $this->formatService->prettyBytes($row['DATA_LENGTH']),
                'index' => $this->formatService->prettyBytes($row['INDEX_LENGTH']),
                'overhead' => $this->formatService->prettyBytes($row['DATA_FREE']),
            ];
        });

        return view('admin.repair', [
            'tables' => $tables,
            'results' => null,
        ]);
    }

    public function run(RepairRequest $request): View
    {
        $validated = $request->validated();
        /** @var array<int, string> $selected */
        $selected = (array) $validated['table'];
        $optimize = isset($validated['optimize']);
        $repair = isset($validated['repair']);

        $results = collect();

        foreach ($selected as $table) {
            $results->push($this->maintain('CHECK', $table, 'db_check_ok'));

            if ($optimize) {
                $results->push($this->maintain('OPTIMIZE', $table, 'db_opt'));
            }

            if ($repair) {
                $results->push($this->maintain('REPAIR', $table, 'db_rep'));
            }
        }

        return view('admin.repair', [
            'tables' => collect(),
            'results' => $results,
        ]);
    }

    /**
     * What the database said: these statements never fail, a broken table
     * or an engine without the operation is told in their answer (which
     * nobody read, the page said "OK" to everything).
     *
     * @return array{table: string, result: string, ok: bool}
     */
    private function maintain(string $operation, string $table, string $done): array
    {
        $ok = false;
        $told = [];

        foreach (DB::select($operation . ' TABLE `' . str_replace('`', '``', $table) . '`') as $row) {
            $answer = (array) $row;
            $type = is_string($answer['Msg_type'] ?? null) ? strtolower($answer['Msg_type']) : '';
            $text = is_string($answer['Msg_text'] ?? null) ? $answer['Msg_text'] : '';

            if ($type === 'status' && ($text === 'OK' || str_contains($text, 'up to date'))) {
                $ok = true;

                continue;
            }

            $told[] = $text;
        }

        return ['table' => $table, 'result' => $ok ? (string) __('admin/repair.' . $done) : implode(' ', $told), 'ok' => $ok];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function getAllTables(): Collection
    {
        /** @var Collection<int, array<string, mixed>> $result */
        $result = collect(DB::select(
            'SELECT TABLE_NAME, DATA_LENGTH, INDEX_LENGTH, DATA_FREE
            FROM information_schema.TABLES
            WHERE table_schema = ?',
            [DB::getDatabaseName()]
        ))->map(fn (object $row) => (array) $row);

        return $result;
    }
}
