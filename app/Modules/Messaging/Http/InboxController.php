<?php

namespace App\Modules\Messaging\Http;

use App\Core\Http\PublicAddress;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Messaging\Channels;
use App\Modules\Messaging\EventCatalogue;
use App\Modules\Messaging\MessageWriter;
use App\Modules\Messaging\Models\Message;
use App\Modules\Messaging\Models\PushSubscription;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** A person's own messages, and what they want to be told. The same for merchants and customers. */
class InboxController
{
    public function __construct(private readonly MessageWriter $writer, private readonly Channels $channels) {}

    public static function unread(User $user): int
    {
        return Message::query()->where('user_id', $user->id)->where('channel', 'inbox')->whereNull('read_at')->limit(100)->count();
    }

    public function index(Request $request): View
    {
        return view('account.messages', ['area' => $this->area($request->user()), 'messages' => Message::query()->where('user_id', $request->user()->id)->where('channel', 'inbox')->orderByDesc('id')->simplePaginate(30)]);
    }

    /** Opening a message marks it as read and leads to what it is about. */
    public function open(Request $request, Message $message): RedirectResponse
    {
        abort_unless($message->user_id === $request->user()->id && $message->channel === 'inbox', 404);
        $message->read_at ?? $message->update(['read_at' => now()]);

        return redirect()->to($message->url ?? url()->previous());
    }

    public function readAll(Request $request): RedirectResponse
    {
        Message::query()->where('user_id', $request->user()->id)->where('channel', 'inbox')->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }

    public function choices(Request $request): View
    {
        return view('account.message-choices', ['area' => $this->area($request->user()), 'user' => $request->user(), 'events' => $this->events($request->user()), 'ways' => $this->ways($request->user()), 'writer' => $this->writer, 'audience' => $this->audience($request->user())]);
    }

    public function save(Request $request, TenantContext $context): RedirectResponse
    {
        $on = $request->validate(['on' => ['nullable', 'array'], 'on.*' => ['string', 'max:60']])['on'] ?? [];
        $rows = [];

        foreach (array_keys($this->events($request->user())) as $event) {
            foreach (array_keys($this->ways($request->user())) as $channel) {
                $rows[] = ['tenant_id' => $context->idOrFail(), 'user_id' => $request->user()->id, 'event' => $event, 'channel' => $channel, 'is_on' => in_array("{$event}|{$channel}", $on, true)];
            }
        }

        DB::table('message_preferences')->upsert($rows, ['tenant_id', 'user_id', 'event', 'channel'], ['is_on']);

        return back()->with('status', __('Saved.'));
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:700'], 'keys.p256dh' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{80,100}={0,2}\z/'], 'keys.auth' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{20,30}={0,2}\z/']]);
        PublicAddress::check($data['endpoint']);
        $hash = hash('sha256', $data['endpoint']);
        // Someone else signed in at this browser before: from now on it belongs to this person, who holds its keys.
        DB::transaction(function () use ($data, $hash, $request) {
            DB::table('push_subscriptions')->where('endpoint_hash', $hash)->delete();
            PushSubscription::create(['user_id' => $request->user()->id, 'endpoint' => $data['endpoint'], 'endpoint_hash' => $hash, 'p256dh' => $data['keys']['p256dh'], 'auth' => $data['keys']['auth'], 'device' => mb_substr((string) $request->userAgent(), 0, 120)]);
        });

        return response()->json(['message' => __('This browser shows push messages now.')], 201);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        PushSubscription::query()->where('user_id', $request->user()->id)->where('endpoint_hash', hash('sha256', (string) $request->input('endpoint')))->delete();

        return response()->json(['message' => __('This browser no longer shows push messages.')]);
    }

    private function audience(User $user): string
    {
        return $user->type === UserType::Merchant ? 'merchant' : 'sender';
    }

    private function area(User $user): string
    {
        return $user->type === UserType::Merchant ? 'tenant.portal' : 'tenant.account';
    }

    /** @return array<string, array<string, mixed>> */
    private function events(User $user): array
    {
        return array_filter(EventCatalogue::all(), fn ($e) => isset($e['to'][$this->audience($user)]) && (! isset($e['permission']) || $user->hasPermission($e['permission'])));
    }

    /** @return array<string, string> ways that can reach this person at all */
    private function ways(User $user): array
    {
        return array_filter(EventCatalogue::CHANNELS, fn ($c) => $this->channels->has($c) && (! in_array($c, ['sms', 'whatsapp'], true) || filled($user->phone)), ARRAY_FILTER_USE_KEY);
    }
}
