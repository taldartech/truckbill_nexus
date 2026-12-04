<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Communications\InAppNotificationService;
use App\Models\InAppNotification;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Routing\Exception\ExceptionInterface;

final class NotificationCentreController extends Controller
{
    public function __construct(
        private readonly InAppNotificationService $notifications,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $category = (string) $request->query('category', '');
        $read = (string) $request->query('read', 'all');

        $paginator = $this->notifications
            ->historyQuery($user, $category, $read === 'all' ? null : $read)
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('notifications/index', [
            'filters' => [
                'category' => $category,
                'read' => $read,
            ],
            'unread_count' => $this->notifications->unreadCount($user),
            'notifications' => [
                'data' => $paginator->getCollection()->map(fn (InAppNotification $row): array => [
                    'id' => $row->id,
                    'category' => $row->category,
                    'title' => $row->title,
                    'body' => $row->body,
                    'read_at' => $row->read_at?->toIso8601String(),
                    'created_at' => $row->created_at?->toIso8601String(),
                    'route_name' => $row->route_name,
                    'route_params' => $row->route_params,
                    'action_url' => $this->resolveActionUrl($row->route_name, $row->route_params),
                    'mark_read_url' => route('notifications.mark-read', ['notification' => $row]),
                ])->values(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'total' => $paginator->total(),
                ],
            ],
            'links' => [
                'index' => route('notifications.index'),
                'mark_all_read' => route('notifications.mark-all-read'),
            ],
        ]);
    }

    public function markRead(Request $request, InAppNotification $notification): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->notifications->markRead($user, $notification);

        return redirect()
            ->route('notifications.index')
            ->with('success', 'Notification marked as read.');
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $count = $this->notifications->markAllRead($user);

        return redirect()
            ->route('notifications.index')
            ->with('success', $count > 0 ? 'All notifications marked as read.' : 'No unread notifications.');
    }

    /**
     * @return array{
     *     unread_count: int,
     *     recent: array<int, array{
     *         id: string,
     *         category: string,
     *         title: string,
     *         body: string,
     *         read_at: string|null,
     *         created_at: string|null,
     *         route_name: string|null,
     *         route_params: array<string, mixed>|null
     *     }>
     * }
     */
    public function feed(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();

        return [
            'unread_count' => $this->notifications->unreadCount($user),
            'recent' => $this->notifications->recent($user, 8)->map(fn (InAppNotification $row): array => [
                'id' => $row->id,
                'category' => $row->category,
                'title' => $row->title,
                'body' => $row->body,
                'read_at' => $row->read_at?->toIso8601String(),
                'created_at' => $row->created_at?->toIso8601String(),
                'route_name' => $row->route_name,
                'route_params' => $row->route_params,
                'action_url' => $this->resolveActionUrl($row->route_name, $row->route_params),
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $params
     */
    private function resolveActionUrl(?string $routeName, ?array $params): ?string
    {
        if (! is_string($routeName) || $routeName === '' || ! Route::has($routeName)) {
            return null;
        }

        try {
            return route($routeName, $params ?? [], false);
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
