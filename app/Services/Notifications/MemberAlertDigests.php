<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\IndustryJobPostStatus;
use App\Models\AcademiaMedicalResidency;
use App\Models\AcademiaPostBaccalaureateProgram;
use App\Models\AcademiaUniversity;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobPost;
use App\Models\Publication;
use App\Models\State;
use App\Models\User;
use App\Models\UserJobPreference;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What goes into the weekly alert emails members opt into at profile setup: new jobs that
 * match their job preferences or field, new publications in their network, and academic
 * programs added in their state. Each method works on the week's new items, loaded once
 * per run, so the weekly command does not query per member.
 */
class MemberAlertDigests
{
    /** How many items an email lists; the rest are counted ("And 4 more"). */
    public const ITEMS_PER_EMAIL = 5;

    private const NETWORKS = ['psychology', 'neuroscience'];

    /**
     * Jobs published (approved) since the given time and open today.
     *
     * @return Collection<int, IndustryJobPost>
     */
    public function newJobs(Carbon $since): Collection
    {
        $today = Carbon::today()->toDateString();

        return IndustryJobPost::query()
            ->visibleToMembers()
            ->where('status', IndustryJobPostStatus::PUBLISHED)
            ->where(fn ($q) => $q->whereNull('announcement_start_date')->orWhere('announcement_start_date', '<=', $today))
            ->where(fn ($q) => $q->whereNull('announcement_end_date')->orWhere('announcement_end_date', '>=', $today))
            ->where(fn ($q) => $q->where('reviewed_at', '>=', $since)
                ->orWhere(fn ($q) => $q->whereNull('reviewed_at')->where('created_at', '>=', $since)))
            ->with(['industry:id,name,created_by', 'state:id,name,code', 'city:id,name'])
            ->latest('id')
            ->get();
    }

    /**
     * The new jobs for this member, best match first: scored against their saved job
     * preferences, or else limited to the network their field of study points to. Their own
     * company's jobs and jobs they already applied to are left out.
     *
     * @param  Collection<int, IndustryJobPost>  $newJobs
     * @return Collection<int, IndustryJobPost>
     */
    public function jobsFor(User $member, Collection $newJobs): Collection
    {
        if ($newJobs->isEmpty()) {
            return collect();
        }

        $preference = UserJobPreference::query()->where('user_id', $member->id)->first();
        $hasPreference = $preference?->hasAnyPreference() ?? false;
        $network = $this->networkOf($member, $preference);

        $appliedJobIds = IndustryJobApplication::query()
            ->where('applicant_id', $member->id)
            ->whereIn('job_id', $newJobs->pluck('id'))
            ->pluck('job_id')
            ->all();

        return $newJobs
            ->reject(fn (IndustryJobPost $job): bool => $job->created_by === $member->id
                || $job->industry?->created_by === $member->id
                || in_array($job->id, $appliedJobIds, true))
            ->map(fn (IndustryJobPost $job): array => [
                'job' => $job,
                'score' => $hasPreference
                    ? $this->preferenceScore($job, $preference)
                    : (int) ($network === null || Str::lower((string) $job->network_type) === $network),
            ])
            ->filter(fn (array $match): bool => $match['score'] > 0)
            ->sortBy([['score', 'desc'], [fn (array $match): int => $match['job']->id, 'desc']])
            ->pluck('job')
            ->values();
    }

    /**
     * @return array{title: string, meta: ?string, url: string}
     */
    public function jobItem(IndustryJobPost $job): array
    {
        $place = collect([$job->city?->name, $job->state?->code ?? $job->state?->name])->filter()->implode(', ');

        return [
            'title' => (string) $job->job_title,
            'meta' => collect([$job->industry?->name, $place, $this->label($job->work_mode)])->filter()->implode(' · ') ?: null,
            'url' => $this->frontendLink('/mu/jobs-details/'.$job->id),
        ];
    }

    /**
     * Live publications added since the given time.
     *
     * @return Collection<int, Publication>
     */
    public function newPublications(Carbon $since): Collection
    {
        return Publication::query()
            ->visibleToMembers()
            ->whereIn('status', Publication::LIVE_STATUSES)
            ->where('created_at', '>=', $since)
            ->with(['industry:id,name', 'creator:id,first_name,last_name'])
            ->latest('id')
            ->get();
    }

    /**
     * The new publications in this member's network (all of them when their network is
     * unknown), not counting their own.
     *
     * @param  Collection<int, Publication>  $newPublications
     * @return Collection<int, Publication>
     */
    public function publicationsFor(User $member, Collection $newPublications): Collection
    {
        $network = $this->networkOf($member, UserJobPreference::query()->where('user_id', $member->id)->first());

        return $newPublications
            ->reject(fn (Publication $publication): bool => $publication->creator_id === $member->id)
            ->filter(fn (Publication $publication): bool => $network === null
                || Str::lower((string) $publication->network_type) === $network)
            ->values();
    }

    /**
     * @return array{title: string, meta: ?string, url: string}
     */
    public function publicationItem(Publication $publication): array
    {
        $by = $publication->industry?->name
            ?? trim(($publication->creator?->first_name ?? '').' '.($publication->creator?->last_name ?? ''));

        return [
            'title' => (string) $publication->title,
            'meta' => collect([$by ?: null, $this->label($publication->publication_type)])->filter()->implode(' · ') ?: null,
            'url' => $this->frontendLink($this->publicationsPath($publication->network_type).'/'.$publication->id),
        ];
    }

    public function publicationsBrowseUrl(User $member): string
    {
        $network = $this->networkOf($member, UserJobPreference::query()->where('user_id', $member->id)->first());

        return $this->frontendLink($this->publicationsPath($network));
    }

    /**
     * Universities, medical residencies and post-baccalaureate programs added since the
     * given time, grouped by state id.
     *
     * @return Collection<int, list<array{title: string, meta: ?string, url: string}>>
     */
    public function newProgramsByState(Carbon $since): Collection
    {
        $codes = State::query()->pluck('code', 'id');
        $programs = collect();

        AcademiaUniversity::query()->where('created_at', '>=', $since)->latest('id')->get()
            ->each(fn ($row) => $programs->push([$row->state_id, $row->name, 'University', $row->location, 'grad-undergrad-programs']));
        AcademiaMedicalResidency::query()->where('created_at', '>=', $since)->latest('id')->get()
            ->each(fn ($row) => $programs->push([$row->state_id, $row->program_name, 'Medical residency', $row->location, 'medical-residencies']));
        AcademiaPostBaccalaureateProgram::query()->where('created_at', '>=', $since)->latest('id')->get()
            ->each(fn ($row) => $programs->push([$row->state_id, $row->program_name, 'Post-baccalaureate program', $row->location, 'post-baccalaureate-programs']));

        return $programs
            ->filter(fn (array $program): bool => $program[0] !== null && isset($codes[$program[0]]))
            ->groupBy(fn (array $program): int => (int) $program[0])
            ->map(fn (Collection $rows, int $stateId): array => $rows->map(fn (array $program): array => [
                'title' => (string) $program[1],
                'meta' => collect([$program[2], $program[3]])->filter()->implode(' · ') ?: null,
                'url' => $this->frontendLink('/mu/academia/'.Str::lower((string) $codes[$stateId]).'/'.$program[4]),
            ])->values()->all());
    }

    /**
     * psychology or neuroscience: from the member's job preference, else from their field of
     * study. Null when neither says.
     */
    public function networkOf(User $member, ?UserJobPreference $preference): ?string
    {
        $preferred = Str::lower(trim((string) $preference?->network_type));
        if (in_array($preferred, self::NETWORKS, true)) {
            return $preferred;
        }

        $field = Str::lower((string) $member->profile?->field_study);

        return match (true) {
            str_contains($field, 'neuro') => 'neuroscience',
            str_contains($field, 'psych'), str_contains($field, 'counsel') => 'psychology',
            default => null,
        };
    }

    /**
     * Same signals as the Recommended Jobs feed: title and position keywords weigh most,
     * then network, category, offering, work mode, employment type and location.
     */
    private function preferenceScore(IndustryJobPost $job, UserJobPreference $preference): int
    {
        $score = 0;
        $haystack = Str::lower($job->job_title.' '.$job->position);

        foreach ([$preference->job_title, $preference->position] as $text) {
            foreach (preg_split('/[^\pL\pN]+/u', Str::lower((string) $text)) ?: [] as $word) {
                if (mb_strlen($word) >= 3 && str_contains($haystack, $word)) {
                    $score += 3;
                }
            }
        }

        $equals = fn (?string $wanted, ?string $actual): bool => filled($wanted)
            && Str::lower(trim($wanted)) === Str::lower(trim((string) $actual));

        $score += $equals($preference->network_type, $job->network_type) ? 2 : 0;
        $score += filled($preference->category) && str_contains(Str::lower((string) $job->category), Str::lower(trim($preference->category))) ? 2 : 0;
        $score += $equals($preference->employment_offering, $job->employment_offering) ? 2 : 0;
        $score += $equals($preference->work_mode, $job->work_mode) ? 2 : 0;
        $score += $equals($preference->employment_type, $job->employment_type) ? 2 : 0;
        $score += $preference->state_id && $preference->state_id === $job->state_id ? 2 : 0;
        $score += $preference->city_id && $preference->city_id === $job->city_id ? 2 : 0;

        return $score;
    }

    private function publicationsPath(?string $network): string
    {
        $network = in_array(Str::lower((string) $network), self::NETWORKS, true) ? Str::lower((string) $network) : 'psychology';

        return "/mu/{$network}-network/industry/publications";
    }

    private function label(?string $value): ?string
    {
        return filled($value) ? Str::headline((string) $value) : null;
    }

    private function frontendLink(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
