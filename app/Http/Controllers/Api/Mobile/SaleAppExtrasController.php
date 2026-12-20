<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Api\Mobile\Concerns\MobileApiResponses;
use App\Http\Controllers\Controller;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales App v1.1 extras (/api/v1/sale/*):
 *  push device tokens, in-app notification feed, order edit history.
 *  japspos has no team chat → `chat_enabled: false` tells the app to hide it.
 */
class SaleAppExtrasController extends Controller
{
    use MobileApiResponses;

    protected function user(): User
    {
        return auth()->user();
    }

    // ============================================================ Push + notifications

    public function registerToken(Request $request)
    {
        $u = $this->user();
        $data = $request->validate([
            'token' => 'required|string|max:512',
            'platform' => 'nullable|string|max:20',
        ]);
        DB::table('sale_app_device_tokens')->updateOrInsert(
            ['token' => $data['token']],
            [
                'business_id' => (int) $u->business_id,
                'user_id' => (int) $u->id,
                'platform' => $data['platform'] ?? null,
                'last_seen_at' => now(),
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return $this->ok(['registered' => true]);
    }

    public function removeToken(Request $request)
    {
        $token = (string) $request->input('token', '');
        DB::table('sale_app_device_tokens')
            ->where('user_id', $this->user()->id)
            ->when($token !== '', fn ($q) => $q->where('token', $token))
            ->delete();

        return $this->ok(null, 'Removed.');
    }

    public function notifications(Request $request)
    {
        $u = $this->user();
        $after = (int) $request->input('after', 0);
        $rows = DB::table('sale_app_notifications')
            ->where('user_id', $u->id)
            ->when($after > 0, fn ($q) => $q->where('id', '>', $after))
            ->orderByDesc('id')
            ->limit($after > 0 ? 50 : max(1, min(100, (int) ($request->input('limit') ?: 50))))
            ->get()
            ->map(fn ($n) => [
                'id' => (int) $n->id,
                'type' => $n->type,
                'title' => $n->title,
                'body' => (string) $n->body,
                'important' => (bool) $n->important,
                'data' => json_decode((string) $n->data, true) ?: (object) [],
                'read' => $n->read_at !== null,
                'created_at' => \Carbon\Carbon::parse($n->created_at)->toIso8601String(),
            ])
            ->values();

        return $this->ok([
            'notifications' => $rows,
            'unread' => DB::table('sale_app_notifications')->where('user_id', $u->id)->whereNull('read_at')->count(),
            'unread_chat' => 0,
            'chat_enabled' => false,
            'latest_id' => (int) (DB::table('sale_app_notifications')->where('user_id', $u->id)->max('id') ?? 0),
        ]);
    }

    public function markNotificationsRead(Request $request)
    {
        $ids = array_filter(array_map('intval', (array) $request->input('ids', [])));
        DB::table('sale_app_notifications')
            ->where('user_id', $this->user()->id)
            ->whereNull('read_at')
            ->when($ids !== [], fn ($q) => $q->whereIn('id', $ids))
            ->update(['read_at' => now(), 'updated_at' => now()]);

        return $this->ok(null);
    }

    // ============================================================ Order edit history

    public function orderRevisions(Request $request, $id)
    {
        $u = $this->user();
        $order = \App\Transaction::where('business_id', $u->business_id)->findOrFail($id);
        if ((int) $order->created_by !== (int) $u->id && ! $u->can('so.view_all')) {
            return $this->fail('Order not found.', 404);
        }
        if (! Schema::hasTable('sale_order_revisions')) {
            return $this->ok(['revisions' => []]);
        }

        $names = User::where('business_id', $u->business_id)->get(['id', 'first_name', 'last_name', 'username'])
            ->mapWithKeys(fn ($x) => [$x->id => trim($x->first_name.' '.$x->last_name) ?: $x->username]);

        $rows = DB::table('sale_order_revisions')
            ->where('transaction_id', $order->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'user' => $names[$r->user_id] ?? null,
                'source' => $r->source,
                'old_total' => (float) $r->old_total,
                'new_total' => (float) $r->new_total,
                'changes' => json_decode((string) $r->changes, true) ?: [],
                'created_at' => \Carbon\Carbon::parse($r->created_at)->toIso8601String(),
            ])->values();

        return $this->ok(['revisions' => $rows]);
    }
}
