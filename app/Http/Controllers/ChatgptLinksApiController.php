<?php

namespace App\Http\Controllers;

use App\Support\ChatgptLinks;
use App\Support\PipelineResolver;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * The ChatGPT-Enterprise-SMB section's signup links, for the outreach agent. Token-gated
 * and throttled with the rest of /api/outreach (routes/api.php).
 *
 *   POST /api/outreach/chatgpt-links/import   upsert links by URL, from OpenAI's sheet
 *   GET  /api/outreach/chatgpt-links/summary  links by status, and the section's numbers
 */
class ChatgptLinksApiController extends Controller
{
    public function import(Request $request)
    {
        $links = $request->input('links');
        $batch = $request->input('batch');

        if (! is_array($links) || ! array_is_list($links)) {
            return response()->json([
                'error' => 'invalid_links',
                'message' => 'Send "links" as a list of {url, shared_with, shared_at, redeemed, redeemed_at, customer}.',
            ], 422);
        }

        if (count($links) > ChatgptLinks::MAX_IMPORT) {
            return response()->json([
                'error' => 'too_many_links',
                'message' => 'Send at most '.ChatgptLinks::MAX_IMPORT.' links per request.',
            ], 422);
        }

        $result = ChatgptLinks::import($links, is_string($batch) ? $batch : null);

        return response()->json(array_merge(['action' => 'imported'], $result, [
            'links' => ChatgptLinks::totals(),
        ]));
    }

    public function summary()
    {
        $pipelineId = ChatgptLinks::pipelineId();

        $stages = $pipelineId
            ? DB::table('lead_pipeline_stages')
                ->where('lead_pipeline_id', $pipelineId)
                ->orderBy('sort_order')
                ->pluck('code')
            : collect();

        return response()->json([
            'section' => ChatgptLinks::SECTION,
            'pipeline_id' => $pipelineId,
            'first_stage' => PipelineResolver::forSource(ChatgptLinks::SECTION)['stage_code'],
            'stages' => $stages,
            'links' => ChatgptLinks::totals(),
            'leads' => ChatgptLinks::sectionStats(),
        ]);
    }
}
