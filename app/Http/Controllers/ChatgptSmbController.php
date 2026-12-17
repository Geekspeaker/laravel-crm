<?php

namespace App\Http\Controllers;

use App\Support\ChatgptLinks;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Webkul\Lead\Models\Lead;

/**
 * The ChatGPT-Enterprise-SMB section in the admin: its lead board, the Signup links page
 * with its CSV, and the link actions on a section lead (give, mark redeemed, release).
 * Routes: packages/Webkul/Admin/src/Routes/Admin/chatgpt-smb-routes.php.
 */
class ChatgptSmbController extends Controller
{
    /** The section's lead board: Krayin's board, on the section's pipeline. */
    public function leads()
    {
        $pipelineId = ChatgptLinks::pipelineId();

        return redirect()->route('admin.leads.index', $pipelineId ? ['pipeline_id' => $pipelineId] : []);
    }

    public function index(Request $request)
    {
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, ChatgptLinks::STATUSES, true) ? $status : null;

        $search = $request->query('q');
        $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';

        return view('admin::chatgpt-smb.links', [
            'links' => $this->query($status, $search)->paginate(50)->withQueryString(),
            'status' => $status,
            'search' => $search,
            'totals' => ChatgptLinks::totals(),
            'stats' => ChatgptLinks::sectionStats(),
        ]);
    }

    /** Every link, in OpenAI's four columns first, for when they ask for it. */
    public function export()
    {
        $filename = 'chatgpt-signup-links-'.now()->toDateString().'.csv';

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');

            fputcsv($out, ['Code URL', 'Date of Code Shared', 'Date of Code Redeemed', 'Customer Name', 'Status', 'Shared with'], ',', '"', '');

            $this->query(null, '')->chunk(500, function ($links) use ($out) {
                foreach ($links as $link) {
                    fputcsv($out, array_map([ChatgptLinks::class, 'csvCell'], [
                        $link->url,
                        $link->shared_at,
                        $link->redeemed_at,
                        $link->lead_title ?? $link->customer_name,
                        $link->status,
                        $link->shared_with,
                    ]), ',', '"', '');
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function give(int $id)
    {
        $lead = Lead::findOrFail($id);

        if (! ChatgptLinks::isSectionLead($lead)) {
            session()->flash('error', 'Only a '.ChatgptLinks::SECTION.' lead gets a signup link.');

            return redirect()->route('admin.leads.view', $lead->id);
        }

        $result = ChatgptLinks::giveNext($lead);

        if (is_string($result)) {
            session()->flash('error', $result);
        } else {
            session()->flash('success', 'Link given: '.$result->url);
        }

        return redirect()->route('admin.leads.view', $lead->id);
    }

    public function redeem(Request $request, int $id)
    {
        $request->validate([
            'redeemed_at' => 'nullable|date_format:Y-m-d',
            'seats' => 'nullable|integer|min:0|max:100000',
        ]);

        $link = DB::table(ChatgptLinks::TABLE)->where('id', $id)->first();

        abort_unless($link, 404);

        $seats = $request->filled('seats') ? (int) $request->input('seats') : null;
        $error = ChatgptLinks::redeem($link, $request->input('redeemed_at'), $seats);

        session()->flash($error ? 'error' : 'success', $error ?? 'Marked redeemed.');

        return redirect()->back();
    }

    public function release(int $id)
    {
        $link = DB::table(ChatgptLinks::TABLE)->where('id', $id)->first();

        abort_unless($link, 404);

        $error = ChatgptLinks::release($link);

        session()->flash($error ? 'error' : 'success', $error ?? 'Link put back as unused.');

        return redirect()->back();
    }

    /** Links with the title of the lead each went to, oldest first, as on OpenAI's sheet. */
    private function query(?string $status, string $search)
    {
        $table = ChatgptLinks::TABLE;

        $query = DB::table($table)
            ->leftJoin('leads', 'leads.id', '=', $table.'.lead_id')
            ->select($table.'.*', 'leads.title as lead_title')
            ->orderBy($table.'.id');

        if ($status) {
            $query->where($table.'.status', $status);
        }

        if ($search !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

            $query->where(function ($inner) use ($table, $like) {
                $inner->where($table.'.url', 'like', $like)
                    ->orWhere($table.'.shared_with', 'like', $like)
                    ->orWhere($table.'.customer_name', 'like', $like)
                    ->orWhere('leads.title', 'like', $like);
            });
        }

        return $query;
    }
}
