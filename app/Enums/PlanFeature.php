<?php

declare(strict_types=1);

namespace App\Enums;

enum PlanFeature: string
{
    case COMPANY_PROFILE = 'company_profile';
    case BUILD_NETWORK = 'build_network';
    case COLLABORATION_GROUPS = 'collaboration_groups';
    case DIRECT_MESSAGING = 'direct_messaging';
    case POSTS_ARTICLES_PHOTOS_VIDEOS = 'posts_articles_photos_videos';
    case PROFILE_VIEWS_INSIGHTS = 'profile_views_insights';
    case JOB_APPLICATIONS = 'job_applications';
    case JOB_APPLICATIONS_RECEIVED = 'job_applications_received';
    case CONNECT_ORGANIZATIONS = 'connect_organizations';
    case PRODUCT_ADVERTISEMENT = 'product_advertisement';

    /**
     * Every member, Basic included, can message the people they are connected with. It is not
     * a plan feature an admin can switch off, so it is listed as included on every plan, just
     * above the paid "message anyone" feature.
     */
    public const MESSAGING_CONNECTIONS_LABEL = 'Direct messaging with connections';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function planTypes(): array
    {
        return match ($this) {
            self::COMPANY_PROFILE => [
                PlanType::INDUSTRY->value,
            ],
            self::COLLABORATION_GROUPS => [
                PlanType::PREMIUM->value,
                PlanType::INDUSTRY->value,
            ],
            self::POSTS_ARTICLES_PHOTOS_VIDEOS => [
                PlanType::PREMIUM->value,
                PlanType::INDUSTRY->value,
            ],
            self::BUILD_NETWORK => [
                PlanType::PREMIUM->value,
                PlanType::INDUSTRY->value,
            ],
            self::DIRECT_MESSAGING => [
                PlanType::PREMIUM->value,
                PlanType::INDUSTRY->value,
            ],
            self::CONNECT_ORGANIZATIONS => [
                PlanType::PREMIUM->value,
                PlanType::INDUSTRY->value,
            ],
            self::PRODUCT_ADVERTISEMENT => [
                PlanType::PREMIUM->value,
                PlanType::INDUSTRY->value,
            ],
            self::JOB_APPLICATIONS => [
                PlanType::PREMIUM->value,
                PlanType::INDUSTRY->value,
            ],
            self::JOB_APPLICATIONS_RECEIVED => [PlanType::INDUSTRY->value],
            self::PROFILE_VIEWS_INSIGHTS => [
                PlanType::PREMIUM->value,
                PlanType::INDUSTRY->value,
            ],
        };
    }

    public static function labels(): array
    {
        return [
            self::COMPANY_PROFILE->value => 'Company Profile',
            self::BUILD_NETWORK->value => 'Build Your Network',
            self::COLLABORATION_GROUPS->value => 'Join Collaboration Groups',
            self::DIRECT_MESSAGING->value => 'Direct messaging with all platform users',
            self::POSTS_ARTICLES_PHOTOS_VIDEOS->value => 'Posts, Articles, Photos, Videos',
            self::PROFILE_VIEWS_INSIGHTS->value => 'See Who Viewed Your Profile',
            self::JOB_APPLICATIONS->value => 'Job Applications (Submit CV/Resume)',
            self::JOB_APPLICATIONS_RECEIVED->value => 'Job Applications (Receive CV/Resume)',
            self::CONNECT_ORGANIZATIONS->value => 'Connect with Organizations',
            self::PRODUCT_ADVERTISEMENT->value => 'Product Advertisement',
        ];
    }

    /**
     * The labels members see, in order: the plan features plus the messaging-with-connections
     * row that every plan includes.
     *
     * @return list<string>
     */
    public static function displayLabels(): array
    {
        $labels = [];
        foreach (self::labels() as $slug => $label) {
            if ($slug === self::DIRECT_MESSAGING->value) {
                $labels[] = self::MESSAGING_CONNECTIONS_LABEL;
            }
            $labels[] = $label;
        }

        return $labels;
    }

    /**
     * Every known feature with whether the plan has it, in the order members see them; features
     * stored on the plan but not known here are listed after, as included.
     *
     * @param  array<int, string>  $features
     * @return list<array{key: string, value: bool}>
     */
    public static function listFor(array $features): array
    {
        $labels = self::labels();

        $list = [];
        foreach ($labels as $slug => $label) {
            if ($slug === self::DIRECT_MESSAGING->value) {
                $list[] = ['key' => self::MESSAGING_CONNECTIONS_LABEL, 'value' => true];
            }
            $list[] = ['key' => $label, 'value' => in_array($slug, $features, true)];
        }

        foreach ($features as $slug) {
            if (! isset($labels[$slug])) {
                $list[] = ['key' => str_replace('_', ' ', ucwords($slug, '_')), 'value' => true];
            }
        }

        return $list;
    }
}
