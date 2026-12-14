<?php

namespace App\Services\Social;

use App\Models\Connection;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Mutual connections: members who have an accepted connection with both the viewer
 * and the other person. Suspended or deleted members do not count. Every list that
 * says "mutual connection" (connections, requests, suggestions, followers and
 * following) counts with this one rule, so the numbers agree.
 */
class MutualConnections
{
    /**
     * @param  Collection<int, int|string>  $counterpartIds
     * @param  callable(User): array<string, mixed>  $formatUser  shapes the preview user
     * @return array<int, array{count: int, preview: list<array<string, mixed>>}>
     */
    public function summaries(int $viewerId, Collection $counterpartIds, callable $formatUser): array
    {
        $counterpartIds = $counterpartIds->filter()->map(fn ($id): int => (int) $id)->unique()->values();

        if ($counterpartIds->isEmpty()) {
            return [];
        }

        $viewerConnectionIds = $this->acceptedConnectionIds($viewerId);

        if ($viewerConnectionIds->isEmpty()) {
            return [];
        }

        $viewerSet = array_flip($viewerConnectionIds->all());

        // Accepted connections between one of the viewer's connections and one of the counterparts.
        $links = Connection::query()
            ->accepted()
            ->where(function ($query) use ($viewerConnectionIds, $counterpartIds): void {
                $query->where(function ($q) use ($viewerConnectionIds, $counterpartIds): void {
                    $q->whereIn('sender_id', $viewerConnectionIds->all())
                        ->whereIn('receiver_id', $counterpartIds->all());
                })->orWhere(function ($q) use ($viewerConnectionIds, $counterpartIds): void {
                    $q->whereIn('sender_id', $counterpartIds->all())
                        ->whereIn('receiver_id', $viewerConnectionIds->all());
                });
            })
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->get(['sender_id', 'receiver_id']);

        $mutualIdsByCounterpart = [];
        foreach ($links as $link) {
            $sender = (int) $link->sender_id;
            $receiver = (int) $link->receiver_id;

            if (isset($viewerSet[$sender])) {
                $mutualIdsByCounterpart[$receiver][$sender] = true;
            }
            if (isset($viewerSet[$receiver])) {
                $mutualIdsByCounterpart[$sender][$receiver] = true;
            }
        }

        $previewIds = collect($mutualIdsByCounterpart)->map(fn (array $ids) => array_key_first($ids))->filter()->unique()->values();
        $previewUsers = User::query()
            ->whereIn('id', $previewIds)
            ->get(['id', 'username', 'first_name', 'last_name', 'title', 'profile_image'])
            ->keyBy('id');

        $summaries = [];
        foreach ($counterpartIds as $counterpartId) {
            $mutualIds = array_keys($mutualIdsByCounterpart[$counterpartId] ?? []);
            $mutualIds = array_values(array_diff($mutualIds, [$viewerId, $counterpartId]));
            $first = $mutualIds !== [] ? $previewUsers->get($mutualIds[0]) : null;

            $summaries[$counterpartId] = [
                'count' => count($mutualIds),
                'preview' => $first ? [$formatUser($first)] : [],
            ];
        }

        return $summaries;
    }

    /**
     * @return Collection<int, int>
     */
    private function acceptedConnectionIds(int $userId): Collection
    {
        return Connection::query()
            ->accepted()
            ->where(fn ($query) => $query->where('sender_id', $userId)->orWhere('receiver_id', $userId))
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->get(['sender_id', 'receiver_id'])
            ->map(fn (Connection $connection): int => (int) $connection->sender_id === $userId
                ? (int) $connection->receiver_id
                : (int) $connection->sender_id)
            ->unique()
            ->values();
    }
}
