<?php

namespace Hassanjrao\AiLogSearch\Http\Controllers;

use Hassanjrao\AiLogSearch\Services\LogFileSearchService;
use Hassanjrao\AiLogSearch\Services\LogQueryInterpreter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * AI-assisted log search page. A user picks a log file and writes a natural
 * language request; the request is turned into a filter and applied to the
 * file with a bounded, paginated streaming scan (handles very large files).
 */
class LogSearchController extends Controller
{
    /** @var LogFileSearchService */
    protected $search;

    /** @var LogQueryInterpreter */
    protected $interpreter;

    public function __construct(LogFileSearchService $search, LogQueryInterpreter $interpreter)
    {
        $this->search = $search;
        $this->interpreter = $interpreter;
    }

    public function index()
    {
        return view('ai-log-search::index');
    }

    public function files(): JsonResponse
    {
        return response()->json([
            'files' => $this->search->listFiles(),
        ]);
    }

    /**
     * Interpret a natural-language prompt into a filter and return the first page.
     */
    public function query(Request $request): JsonResponse
    {
        $request->validate([
            'file'   => 'required|string',
            'prompt' => 'required|string|max:2000',
        ]);

        $filter = $this->interpreter->interpret(
            $request->input('prompt'),
            $this->fileDate($request->input('file'))
        );

        $result = $this->search->search(
            $request->input('file'),
            $filter,
            0,
            $this->limit($request)
        );

        return response()->json([
            'filter'      => $this->search->normalizeFilter($filter),
            'explanation' => $filter['explanation'] ?? '',
        ] + $result);
    }

    /**
     * Continue paging with an already-known filter (load more / manual filter).
     * Offset is a byte position to resume scanning backward from (0 = end of file).
     */
    public function results(Request $request): JsonResponse
    {
        $request->validate([
            'file'   => 'required|string',
            'filter' => 'nullable|array',
            'offset' => 'nullable|integer|min:0',
        ]);

        $result = $this->search->search(
            $request->input('file'),
            (array) $request->input('filter', []),
            (int) $request->input('offset', 0),
            $this->limit($request)
        );

        return response()->json($result);
    }

    protected function limit(Request $request): int
    {
        $max = $this->search->maxEntriesPerPage();
        $limit = (int) $request->input('limit', $max);

        return max(1, min($limit, $max));
    }

    /**
     * Best-effort extraction of the YYYY-MM-DD date from a daily log file name.
     */
    protected function fileDate(?string $fileName): ?string
    {
        if ($fileName && preg_match('/(\d{4}-\d{2}-\d{2})/', $fileName, $m)) {
            return $m[1];
        }

        return null;
    }
}
