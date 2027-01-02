<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\IndustryJobPost;
use App\Models\Publication;
use App\Models\State;
use App\Models\User;
use App\Notifications\WeeklyDigestNotification;
use App\Services\Notifications\BulkEmailBudget;
use App\Services\Notifications\MemberAlertDigests;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The Monday email members turn on at profile setup, on the profile page or in
 * Settings > Notifications: new jobs, publications and programs of the last 7 days, one
 * section per switch that is on and has something new. Runs daily: on Monday it starts
 * the week's emails; on other days it only finishes a week the daily bulk email limit
 * cut short. A member gets it at most once a week.
 */
class SendMemberAlertDigests extends Command
{
    protected $signature = 'member-alerts:send-weekly';

    protected $description = 'Email members their Monday digest of new jobs, publications and programs, within the daily bulk email limit';

    public function handle(MemberAlertDigests $digests, BulkEmailBudget $budget): int
    {
        $week = now()->startOfWeek()->toDateString();
        $unfinishedKey = "member-alerts:unfinished:{$week}";

        if (! now()->isMonday() && ! Cache::has($unfinishedKey)) {
            $this->info('No weekly email to send today.');

            return self::SUCCESS;
        }

        $since = now()->subDays(7);
        $jobs = $digests->newJobs($since);
        $publications = $digests->newPublications($since);
        $programsByState = $digests->newProgramsByState($since);

        if ($jobs->isEmpty() && $publications->isEmpty() && $programsByState->isEmpty()) {
            Cache::forget($unfinishedKey);
            $this->info('Nothing new this week; no weekly emails sent.');

            return self::SUCCESS;
        }

        $stateNames = State::query()->whereKey($programsByState->keys())->pluck('name', 'id');
        $sent = 0;
        $cutShort = false;

        User::query()
            ->visibleToMembers()
            ->excludeAdmins()
            ->where('is_verified', true)
            ->whereHas('profile', fn (Builder $profile) => $profile->where(fn (Builder $q) => $q
                ->where('notify_jobs', true)
                ->orWhere('notify_publications', true)
                ->orWhere('notify_residency', true)))
            ->with('profile')
            ->chunkById(200, function (Collection $members) use ($digests, $budget, $jobs, $publications, $programsByState, $stateNames, $week, &$sent, &$cutShort): bool {
                foreach ($members as $member) {
                    $sentKey = "member-alerts:digest:{$member->id}:{$week}";
                    if (Cache::has($sentKey)) {
                        continue;
                    }

                    $sections = $this->sectionsFor($member, $digests, $jobs, $publications, $programsByState, $stateNames);
                    if ($sections === []) {
                        continue;
                    }

                    if (! $budget->take()) {
                        $cutShort = true;

                        return false;
                    }

                    $member->notify(new WeeklyDigestNotification($sections));
                    Cache::put($sentKey, true, now()->addDays(8));
                    $sent++;
                }

                return true;
            });

        if ($cutShort) {
            Cache::put($unfinishedKey, true, now()->addDays(7));
            $this->warn("Sent {$sent} weekly emails; today's bulk email limit is reached, the rest go out tomorrow.");
        } else {
            Cache::forget($unfinishedKey);
            $this->info("Sent {$sent} weekly emails.");
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, IndustryJobPost>  $jobs
     * @param  Collection<int, Publication>  $publications
     * @param  Collection<int, list<array{title: string, meta: ?string, url: string}>>  $programsByState
     * @param  Collection<int, string>  $stateNames
     * @return list<array{category: string, noun: string, title: string, items: list<array{title: string, meta?: ?string, url: string}>, total: int, linkLabel: string, linkUrl: string}>
     */
    private function sectionsFor(User $member, MemberAlertDigests $digests, Collection $jobs, Collection $publications, Collection $programsByState, Collection $stateNames): array
    {
        $profile = $member->profile;
        $limit = MemberAlertDigests::ITEMS_PER_EMAIL;
        $sections = [];

        if ($profile->notify_jobs && $jobs->isNotEmpty()) {
            $matches = $digests->jobsFor($member, $jobs);
            if ($matches->isNotEmpty()) {
                $sections[] = [
                    'category' => 'job_alerts',
                    'noun' => 'job',
                    'title' => 'New jobs in your field',
                    'items' => $matches->take($limit)->map(fn ($job) => $digests->jobItem($job))->values()->all(),
                    'total' => $matches->count(),
                    'linkLabel' => 'See all jobs',
                    'linkUrl' => rtrim((string) config('app.frontend_url'), '/').'/mu/jobs',
                ];
            }
        }

        if ($profile->notify_publications && $publications->isNotEmpty()) {
            $matches = $digests->publicationsFor($member, $publications);
            if ($matches->isNotEmpty()) {
                $sections[] = [
                    'category' => 'publication_alerts',
                    'noun' => 'publication',
                    'title' => 'New publications',
                    'items' => $matches->take($limit)->map(fn ($publication) => $digests->publicationItem($publication))->values()->all(),
                    'total' => $matches->count(),
                    'linkLabel' => 'Browse publications',
                    'linkUrl' => $digests->publicationsBrowseUrl($member),
                ];
            }
        }

        $stateId = (int) $profile->state_id;
        if ($profile->notify_residency && $stateId && $programsByState->has($stateId)) {
            $programs = $programsByState->get($stateId);
            $sections[] = [
                'category' => 'program_updates',
                'noun' => 'program',
                'title' => 'New programs in '.$stateNames->get($stateId),
                'items' => array_slice($programs, 0, $limit),
                'total' => count($programs),
                'linkLabel' => 'Explore Academia',
                'linkUrl' => $programs[0]['url'],
            ];
        }

        return $sections;
    }
}
