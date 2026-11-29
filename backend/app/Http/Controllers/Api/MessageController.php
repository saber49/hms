<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Support\FileAccess;
use App\Support\TenantUserResolver;

class MessageController extends Controller
{
    public function conversations(Request $request)
    {
        $userId = $this->getTenantUserId($request);
        if (!$userId) return response()->json(['error' => 'Kein Chat-Profil für dieses Konto gefunden'], 403);

        $conversations = DB::connection('tenant')->select("
            SELECT c.id, c.title, c.created_by, c.created_at, c.updated_at,
                   u.full_name AS creator_name,
                   (SELECT cm.message FROM chat_messages cm WHERE cm.conversation_id = c.id ORDER BY cm.id DESC LIMIT 1) AS last_message,
                   (SELECT cm.created_at FROM chat_messages cm WHERE cm.conversation_id = c.id ORDER BY cm.id DESC LIMIT 1) AS last_message_at,
                   (SELECT cm.sender_id FROM chat_messages cm WHERE cm.conversation_id = c.id ORDER BY cm.id DESC LIMIT 1) AS last_sender_id,
                   (SELECT u2.full_name FROM chat_messages cm2 JOIN users u2 ON u2.id = cm2.sender_id WHERE cm2.conversation_id = c.id ORDER BY cm2.id DESC LIMIT 1) AS last_sender_name,
                   (SELECT COUNT(*) FROM chat_messages cm3 WHERE cm3.conversation_id = c.id AND cm3.created_at > COALESCE(cp.last_read_at, '1970-01-01')) AS unread_count
            FROM chat_conversations c
            JOIN chat_participants cp ON cp.conversation_id = c.id AND cp.user_id = ?
            LEFT JOIN users u ON u.id = c.created_by
            ORDER BY c.updated_at DESC
        ", [$userId]);

        foreach ($conversations as &$conv) {
            // is_creator / is_me: the client's CURRENT_USER.id is the
            // central_users id — a different table than tenant users.id
            // carried by participants — so the client cannot compare
            // ids itself and used to match full_name (breaks on
            // duplicate or renamed names). Flag it here instead.
            $conv->is_creator = (int) $conv->created_by === (int) $userId;
            $conv->participants = DB::connection('tenant')
                ->table('chat_participants as cp')
                ->join('users as u', 'u.id', '=', 'cp.user_id')
                ->where('cp.conversation_id', $conv->id)
                ->select('u.id', 'u.full_name', 'u.role')
                ->get()
                ->map(function ($p) use ($userId) {
                    $p->is_me = (int) $p->id === (int) $userId;
                    return $p;
                });
        }

        return response()->json($conversations);
    }

    public function messages(Request $request)
    {
        $userId = $this->getTenantUserId($request);
        $convId = (int) $request->query('conversation_id');
        if ($convId <= 0) return response()->json(['error' => 'conversation_id erforderlich'], 400);

        $participant = DB::connection('tenant')->table('chat_participants')
            ->where('conversation_id', $convId)->where('user_id', $userId)->first();
        if (!$participant) return response()->json(['error' => 'Kein Zugriff'], 403);

        DB::connection('tenant')->table('chat_participants')
            ->where('conversation_id', $convId)->where('user_id', $userId)
            ->update(['last_read_at' => now()]);

        // Bounded sync: opening a conversation returns the newest 50 rows;
        // polling passes after_id and receives only genuinely new rows.
        $limit = min(100, max(1, (int) $request->query('limit', 50)));
        $afterId = (int) $request->query('after_id', 0);
        $beforeId = (int) $request->query('before_id', 0);

        $query = DB::connection('tenant')
            ->table('chat_messages as m')
            ->join('users as u', 'u.id', '=', 'm.sender_id')
            ->where('m.conversation_id', $convId)
            ->select('m.id', 'm.conversation_id', 'm.sender_id', 'm.message', 'm.image_path', 'm.created_at', 'u.full_name as sender_name');

        if ($afterId > 0) {
            $msgs = $query->where('m.id', '>', $afterId)->orderBy('m.id')->limit(100)->get();
        } elseif ($beforeId > 0) {
            $msgs = $query->where('m.id', '<', $beforeId)->orderByDesc('m.id')->limit($limit)->get()->reverse()->values();
        } else {
            $msgs = $query->orderByDesc('m.id')->limit($limit)->get()->reverse()->values();
        }

        $msgs->each(function ($m) use ($userId) {
            $m->is_me = (int) $m->sender_id === (int) $userId;
            if (!empty($m->image_path)) {
                $m->image_url = FileAccess::signedUrl((string) $m->image_path);
            }
        });

        return response()->json($msgs);
    }

    public function send(Request $request)
    {
        $userId = $this->getTenantUserId($request);
        $convId = (int) $request->input('conversation_id');
        $message = trim((string) $request->input('message', ''));

        if ($convId <= 0 || !$message) return response()->json(['error' => 'conversation_id und message erforderlich'], 400);
        if (mb_strlen($message) > 5000) return response()->json(['error' => 'Nachricht zu lang (max. 5000 Zeichen)'], 422);

        // Only participants may post into a conversation — otherwise any
        // authenticated tenant user could write into arbitrary chats by
        // guessing the id (same guard as messages()).
        $participant = DB::connection('tenant')->table('chat_participants')
            ->where('conversation_id', $convId)->where('user_id', $userId)->first();
        if (!$participant) return response()->json(['error' => 'Kein Zugriff'], 403);

        $id = DB::connection('tenant')->table('chat_messages')->insertGetId([
            'conversation_id' => $convId,
            'sender_id' => $userId,
            'message' => $message,
        ]);

        DB::connection('tenant')->table('chat_conversations')->where('id', $convId)->update(['updated_at' => now()]);
        DB::connection('tenant')->table('chat_participants')
            ->where('conversation_id', $convId)->where('user_id', $userId)
            ->update(['last_read_at' => now()]);

        $this->notifyMentions((int) $convId, $userId, $message);

        $this->broadcastChatChange((int) $convId);
        return response()->json(['success' => true, 'message_id' => $id]);
    }

    /**
     * '@Firstname' (or '@Full Name') in a group chat notifies that member via
     * the in-app bell — link '#chat?conv=<id>' opens the panel straight on
     * this conversation. Best-effort: never blocks sending.
     */
    protected function notifyMentions(int $convId, int $senderId, string $message): void
    {
        if (!str_contains($message, '@')) return;
        try {
            $participants = DB::connection('tenant')->table('chat_participants as cp')
                ->join('users as u', 'u.id', '=', 'cp.user_id')
                ->where('cp.conversation_id', $convId)
                ->where('cp.user_id', '!=', $senderId)
                ->select('u.id', 'u.username', 'u.full_name')
                ->get();
            if ($participants->count() < 2) return;   // direct chat — no mentions

            $hits = [];
            foreach ($participants as $p) {
                $full = trim((string) $p->full_name);
                $first = preg_split('/\s+/u', $full)[0] ?? '';
                if ($first !== '' && preg_match('/@' . preg_quote($first, '/') . '\b/iu', $message)) {
                    $hits[] = $p;
                }
            }
            if (!$hits) return;

            $tenant = \App\Services\TenantService::current();
            if (!$tenant || empty($tenant->id)) return;
            $tenantId = (int) $tenant->id;

            $senderName = DB::connection('tenant')->table('users')->where('id', $senderId)->value('full_name') ?: 'Jemand';
            $convTitle  = DB::connection('tenant')->table('chat_conversations')->where('id', $convId)->value('title');

            // Map tenant.users rows to central user ids — same match the
            // participant picker uses (username OR full_name).
            $centralIds = [];
            foreach ($hits as $p) {
                $cid = DB::table('central_users')
                    ->where('tenant_id', $tenantId)
                    ->where(fn ($q) => $q->where('name', $p->username)->orWhere('full_name', $p->full_name))
                    ->value('id');
                if ($cid) $centralIds[] = (int) $cid;
            }
            if (!$centralIds) return;

            \App\Helpers\NotificationDispatcher::notifyUserIds(
                $tenantId,
                $centralIds,
                'chat.mention',
                $senderName . ' hat dich erwähnt' . ($convTitle ? ' — ' . $convTitle : ''),
                mb_strimwidth($message, 0, 160, '…'),
                '#chat?conv=' . $convId,
                ['conversation_id' => $convId, 'sender' => $senderName]
            );
        } catch (\Throwable $e) {
            Log::warning('chat mention notify failed', ['conv' => $convId, 'error' => $e->getMessage()]);
        }
    }

    public function create(Request $request)
    {
        $userId = $this->getTenantUserId($request);
        $title = trim((string) $request->input('title', ''));
        $participantIds = array_values(array_unique(array_filter(array_map('intval', (array) $request->input('participants', [])))));
        $firstMessage = trim((string) $request->input('message', ''));

        if (empty($participantIds)) return response()->json(['error' => 'Mindestens ein Teilnehmer erforderlich'], 400);
        if (mb_strlen($firstMessage) > 5000) return response()->json(['error' => 'Nachricht zu lang (max. 5000 Zeichen)'], 422);

        if (!in_array($userId, $participantIds, true)) $participantIds[] = $userId;
        $validIds = DB::connection('tenant')->table('users')
            ->whereIn('id', $participantIds)->where('aktiv', 1)->pluck('id')->map(fn ($id) => (int) $id)->all();
        sort($validIds);
        $expected = $participantIds;
        sort($expected);
        if ($validIds !== $expected) return response()->json(['error' => 'Ungültige oder inaktive Teilnehmer'], 422);

        DB::connection('tenant')->beginTransaction();
        try {
            $convId = DB::connection('tenant')->table('chat_conversations')->insertGetId([
                'title' => $title ?: null,
                'created_by' => $userId,
            ]);

            foreach ($participantIds as $pid) {
                DB::connection('tenant')->table('chat_participants')->insert([
                    'conversation_id' => $convId,
                    'user_id' => $pid,
                    'last_read_at' => now(),
                ]);
            }

            if ($firstMessage) {
                DB::connection('tenant')->table('chat_messages')->insert([
                    'conversation_id' => $convId,
                    'sender_id' => $userId,
                    'message' => $firstMessage,
                ]);
            }

            DB::connection('tenant')->commit();
            $this->broadcastChatChange((int) $convId);
            return response()->json(['success' => true, 'conversation_id' => $convId], 201);
        } catch (\Exception $e) {
            DB::connection('tenant')->rollBack();
            return response()->json(['error' => 'Fehler: ' . $e->getMessage()], 500);
        }
    }

    /**
     * POST /messages/add-members — add new members to an existing
     * conversation. Any current participant may add; new members see the
     * full history (last_read_at=now() so they start with no unread count).
     */
    public function addMembers(Request $request)
    {
        $userId = $this->getTenantUserId($request);
        $convId = (int) $request->input('conversation_id');
        $newIds = array_values(array_unique(array_filter(array_map('intval', (array) $request->input('participants', [])))));

        if ($convId <= 0 || empty($newIds)) {
            return response()->json(['error' => 'conversation_id und participants erforderlich'], 400);
        }

        $participant = DB::connection('tenant')->table('chat_participants')
            ->where('conversation_id', $convId)->where('user_id', $userId)->first();
        if (!$participant) return response()->json(['error' => 'Kein Zugriff'], 403);

        $added = 0;
        foreach ($newIds as $pid) {
            // Only active tenant users can join; silently skip the rest.
            $isUser = DB::connection('tenant')->table('users')
                ->where('id', $pid)->where('aktiv', 1)->exists();
            if (!$isUser) continue;
            $exists = DB::connection('tenant')->table('chat_participants')
                ->where('conversation_id', $convId)->where('user_id', $pid)->exists();
            if ($exists) continue;
            DB::connection('tenant')->table('chat_participants')->insert([
                'conversation_id' => $convId,
                'user_id' => $pid,
                'last_read_at' => now(),
            ]);
            $added++;
        }

        DB::connection('tenant')->table('chat_conversations')->where('id', $convId)->update(['updated_at' => now()]);
        if ($added > 0) $this->broadcastChatChange((int) $convId);

        return response()->json(['success' => true, 'added' => $added]);
    }

    public function unread(Request $request)
    {
        $userId = $this->getTenantUserId($request);

        $result = DB::connection('tenant')->selectOne("
            SELECT COALESCE(SUM(sub.unread), 0) AS total_unread FROM (
                SELECT COUNT(*) AS unread
                FROM chat_messages cm
                JOIN chat_participants cp ON cp.conversation_id = cm.conversation_id AND cp.user_id = ?
                WHERE cm.created_at > COALESCE(cp.last_read_at, '1970-01-01')
                  AND cm.sender_id != ?
            ) sub
        ", [$userId, $userId]);

        return response()->json(['unread' => (int)$result->total_unread]);
    }

    public function deleteConversation(Request $request)
    {
        $userId = $this->getTenantUserId($request);
        if (!$userId) return response()->json(['error' => 'Kein Chat-Profil für dieses Konto gefunden'], 403);

        $convId = (int) $request->input('conversation_id');
        if ($convId <= 0) return response()->json(['error' => 'conversation_id erforderlich'], 400);

        // Only a participant of this conversation may delete it — otherwise
        // any authenticated tenant user could delete arbitrary conversations
        // just by guessing the id.
        $participant = DB::connection('tenant')->table('chat_participants')
            ->where('conversation_id', $convId)->where('user_id', $userId)->first();
        if (!$participant) return response()->json(['error' => 'Kein Zugriff'], 403);

        $conv = DB::connection('tenant')->table('chat_conversations')->where('id', $convId)->first();
        if (!$conv) return response()->json(['error' => 'Chat nicht gefunden'], 404);

        $memberIds = DB::connection('tenant')->table('chat_participants')
            ->where('conversation_id', $convId)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $memberCount = count($memberIds);

        // Group chats (3+ members) may only be deleted by their creator.
        // Other members "leave" instead — the group stays alive for the rest.
        if ($memberCount > 2 && (int) $conv->created_by !== (int) $userId) {
            DB::connection('tenant')->table('chat_participants')
                ->where('conversation_id', $convId)->where('user_id', $userId)->delete();
            $this->broadcastChatChange((int) $convId, $memberIds);
            return response()->json(['success' => true, 'left' => true]);
        }

        DB::connection('tenant')->table('chat_conversations')->where('id', $convId)->delete();
        $this->broadcastChatChange((int) $convId, $memberIds);
        return response()->json(['success' => true]);
    }

    public function uploadImage(Request $request)
    {
        $userId = $this->getTenantUserId($request);
        $convId = (int) $request->input('conversation_id');
        if ($convId <= 0) return response()->json(['error' => 'conversation_id erforderlich'], 400);

        // Same write guard as send(): a conversation id must never be enough
        // to inject content into somebody else's chat.
        $participant = DB::connection('tenant')->table('chat_participants')
            ->where('conversation_id', $convId)->where('user_id', $userId)->first();
        if (!$participant) return response()->json(['error' => 'Kein Zugriff'], 403);

        $request->validate(['image' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120']);

        $file = $request->file('image');
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return response()->json(['error' => 'Nur JPG, PNG und WEBP sind erlaubt'], 422);
        }
        $filename = 'chat_' . $convId . '_' . time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $filepath = 'uploads/chat/' . $filename;

        $caption = trim((string) $request->input('message', ''));
        if (mb_strlen($caption) > 1000) return response()->json(['error' => 'Bildunterschrift zu lang'], 422);

        $file->storeAs('uploads/chat', $filename, 'public');

        $id = DB::connection('tenant')->table('chat_messages')->insertGetId([
            'conversation_id' => $convId,
            'sender_id' => $userId,
            'message' => $caption ?: null,
            'image_path' => $filepath,
        ]);

        DB::connection('tenant')->table('chat_conversations')->where('id', $convId)->update(['updated_at' => now()]);
        DB::connection('tenant')->table('chat_participants')
            ->where('conversation_id', $convId)->where('user_id', $userId)
            ->update(['last_read_at' => now()]);
        if ($caption) $this->notifyMentions((int) $convId, $userId, $caption);
        $this->broadcastChatChange((int) $convId);

        return response()->json([
            'success' => true,
            'message_id' => $id,
            'image_path' => $filepath,
            'image_url' => FileAccess::signedUrl($filepath),
        ]);
    }

    public function users(Request $request)
    {
        $userId = $this->getTenantUserId($request);
        if (!$userId) return response()->json(['error' => 'Kein Chat-Profil für dieses Konto gefunden'], 403);

        // Only list tenant users that actually have a live central account
        // for this tenant. This prevents orphan rows in tenant.users
        // (created by tests / manual inserts / failed sync) from leaking
        // into the chat participant picker while being absent from the
        // user management page (which reads from central_users).
        $tenantId = optional($request->user())->tenant_id;

        $centrals = DB::connection('mysql')->table('central_users')
            ->where('tenant_id', $tenantId)
            ->whereRaw("name NOT LIKE 'deleted\\_%'")
            ->where('aktiv', 1)
            ->get(['name', 'full_name']);

        $liveUsernames = $centrals->pluck('name')->filter()->values();
        $liveFullNames = $centrals->pluck('full_name')->filter()->values();

        // Match by username OR full_name — the owner row in tenant.users is
        // historically seeded with username='admin' regardless of the
        // central account's name, so a username-only join would drop the
        // owner from the picker. full_name is the stable identifier here.
        $users = DB::connection('tenant')->table('users')
            ->where('aktiv', 1)
            ->where('id', '!=', $userId)
            ->where(function ($q) use ($liveUsernames, $liveFullNames) {
                $q->whereIn('username', $liveUsernames)
                  ->orWhereIn('full_name', $liveFullNames);
            })
            ->select('id', 'full_name', 'role')
            ->orderBy('full_name')->get();

        return response()->json($users);
    }

    protected function getTenantUserId(Request $request): ?int
    {
        return TenantUserResolver::tenantUserId($request->user(), true);
    }

    /** Targeted chat refresh signal for current/former participants only. */
    protected function broadcastChatChange(int $convId, array $tenantUserIds = []): void
    {
        try {
            if (!$tenantUserIds) {
                $tenantUserIds = DB::connection('tenant')->table('chat_participants')
                    ->where('conversation_id', $convId)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            }
            $tenantId = \App\Services\TenantService::current()->id ?? null;
            if (!$tenantId || !$tenantUserIds) return;
            $centralIds = TenantUserResolver::centralIdsForTenantUserIds((int) $tenantId, $tenantUserIds);
            \App\Helpers\Realtime::changedForUsers($centralIds, 'chat', ['conversation_id' => $convId]);
        } catch (\Throwable $e) {
            Log::debug('chat realtime fanout failed', ['conv' => $convId, 'error' => $e->getMessage()]);
        }
    }

}
