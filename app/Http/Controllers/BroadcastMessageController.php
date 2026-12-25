<?php

namespace App\Http\Controllers;

use App\Models\BroadcastMessage;
use App\Models\User;
use App\Services\BroadcastMessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BroadcastMessageController extends Controller
{
    public function __construct(
        private readonly BroadcastMessageService $broadcastService
    ) {}

    /**
     * Search active recipients within the same tenant company for the @username picker (manager+ only).
     */
    public function searchRecipients(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isManagerOrAbove()) {
            abort(403);
        }

        $company = $this->broadcastService->resolveActiveCompanyForSender($user);
        if ($company === null) {
            return response()->json(['recipients' => []]);
        }

        $rawQuery = trim((string) $request->query('q', ''));
        $needle = mb_strtolower(ltrim($rawQuery, '@'));

        $query = User::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->where('id', '!=', $user->id)
            ->whereHas('employee', function ($eq) use ($company): void {
                $eq->withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('status', 'active');
            })
            ->with(['employee' => fn ($eq) => $eq->withoutGlobalScopes()->with('department')]);

        if ($needle !== '') {
            $pattern = '%'.$needle.'%';
            $query->where(function ($sub) use ($pattern): void {
                $sub->whereRaw('LOWER(username) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$pattern]);
            });
        }

        $recipients = $query
            ->orderBy('name')
            ->limit(12)
            ->get()
            ->map(fn (User $target): array => [
                'id' => $target->id,
                'name' => $target->name,
                'username' => $target->username,
                'department_code' => $target->employee?->department?->code,
                'department_name' => $target->employee?->department?->name,
            ])
            ->values()
            ->all();

        return response()->json([
            'recipients' => $recipients,
        ])->header('Cache-Control', 'private, no-cache');
    }

    /**
     * Create and dispatch (or queue for same-day Clock-In/Out trigger) a broadcast message (manager+ only).
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isManagerOrAbove()) {
            abort(403);
        }

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:2000'],
            'target_scope' => ['required', 'string', 'in:department,company,specific'],
            'trigger_mode' => ['required', 'string', 'in:immediate,after_clock_in,after_clock_out'],
            'recipient_user_ids' => ['required_if:target_scope,specific', 'array'],
            'recipient_user_ids.*' => ['integer', 'distinct'],
        ]);

        $result = $this->broadcastService->createAndDispatch($user, $validated);

        return response()->json([
            'success' => true,
            'message' => __('pwa.broadcast_sent_feedback', [
                'delivered' => $result['delivered_count'],
                'pending' => $result['pending_count'],
            ]),
            'broadcast_id' => $result['broadcast']->id,
            'total_recipients' => $result['total_recipients'],
            'delivered_count' => $result['delivered_count'],
            'pending_count' => $result['pending_count'],
        ], 201);
    }

    /**
     * Retrieve a delivered broadcast message (or sender preview) and mark it read for delivered recipients.
     */
    public function show(Request $request, BroadcastMessage $broadcastMessage): JsonResponse
    {
        $payload = $this->broadcastService->showForUser($request->user(), $broadcastMessage);

        return response()->json($payload)->header('Cache-Control', 'private, no-cache');
    }
}
