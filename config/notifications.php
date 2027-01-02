<?php

declare(strict_types=1);

use App\Notifications;

/*
|--------------------------------------------------------------------------
| Notification preferences
|--------------------------------------------------------------------------
|
| Every notification the platform sends belongs to one category. A member
| turns a category on or off per channel in Settings > Notifications; the
| App\Listeners\EnforceNotificationPreferences listener applies the choice
| before anything is sent. A test fails when a notification class is not
| listed here, so a new notification cannot bypass the member's settings.
|
| channels:  the channels this category really sends on, with the default
|            a member gets until they change it. in_app covers the bell
|            (database) and its live update (broadcast); push is the phone
|            app; email is mail.
| audience:  "all", or "industry" for company owners only.
| locked:    security, billing and Trust & Safety notices. They are always
|            sent and shown as "always on", as on LinkedIn and Facebook.
| hidden:    not shown to members (staff alerts, contact form mail).
| profile_field: the choice lives in this user_profiles column instead of
|            user_notification_preferences, because profile setup and the
|            profile page's Alert Preferences set it too. One value, three
|            places to change it.
|
*/

return [

    /*
    | Bulk email (weekly digest, offers) a day at most. Mail goes through a Gmail account,
    | which blocks all sending for up to a day past about 500 recipients; this keeps bulk
    | mail under it so sign-up codes and login alerts always get through. What is left
    | over goes out the next day. Raise it after moving to an email service.
    */
    'bulk_daily_limit' => (int) env('MEMBER_EMAIL_DAILY_LIMIT', 250),

    'channels' => [
        'in_app' => ['label' => 'In-app', 'description' => 'The bell on Mind Unite'],
        'push' => ['label' => 'Push', 'description' => 'On your phone, from the Mind Unite app'],
        'email' => ['label' => 'Email', 'description' => 'To your sign-in email address'],
    ],

    'categories' => [

        'messages' => [
            'label' => 'Messages',
            'description' => 'New messages from members and companies',
            'audience' => 'all',
            'channels' => ['push' => true],
            'notifications' => [
                Notifications\NewMessageNotification::class,
                Notifications\NewIndustryMessageNotification::class,
            ],
        ],

        'connections' => [
            'label' => 'Connections',
            'description' => 'Connection requests and accepted requests',
            'audience' => 'all',
            'channels' => ['in_app' => true, 'push' => true, 'email' => true],
            'notifications' => [
                Notifications\ConnectionRequestReceivedNotification::class,
                Notifications\ConnectionRequestAcceptedNotification::class,
                Notifications\ConnectionRequestEmailNotification::class,
            ],
        ],

        'post_activity' => [
            'label' => 'Activity on your posts',
            'description' => 'Likes, comments and replies on your posts and comments',
            'audience' => 'all',
            'channels' => ['in_app' => true],
            'notifications' => [
                Notifications\PostLikedNotification::class,
                Notifications\PostCommentedNotification::class,
                Notifications\CommentLikedNotification::class,
                Notifications\CommentRepliedNotification::class,
                Notifications\ReplyLikedNotification::class,
            ],
        ],

        'network_posts' => [
            'label' => 'Posts from your network',
            'description' => 'New posts from people, companies and groups you follow',
            'audience' => 'all',
            'channels' => ['in_app' => true],
            'notifications' => [
                Notifications\NewPostCreatedNotification::class,
            ],
        ],

        'groups' => [
            'label' => 'Groups',
            'description' => 'Group invitations and accepted invitations',
            'audience' => 'all',
            'channels' => ['in_app' => true, 'push' => true],
            'notifications' => [
                Notifications\GroupInvitationNotification::class,
                Notifications\GroupInvitationAcceptedNotification::class,
            ],
        ],

        'profile_views' => [
            'label' => 'Profile views',
            'description' => 'Who viewed your profile and your weekly summary',
            'audience' => 'all',
            'channels' => ['in_app' => true, 'push' => true],
            'notifications' => [
                Notifications\ProfileViewedNotification::class,
                Notifications\ProfileViewsDigestNotification::class,
            ],
        ],

        'job_applications' => [
            'label' => 'Your job applications',
            'description' => 'Updates on jobs you applied to',
            'audience' => 'all',
            'channels' => ['in_app' => true, 'push' => true],
            'notifications' => [
                Notifications\JobApplicationStatusUpdatedNotification::class,
            ],
        ],

        'job_posts' => [
            'label' => 'Your job posts',
            'description' => 'New applicants and review decisions on your company jobs',
            'audience' => 'industry',
            'channels' => ['in_app' => true, 'push' => true],
            'notifications' => [
                Notifications\JobApplicationReceivedNotification::class,
                Notifications\JobStatusUpdatedNotification::class,
                Notifications\JobRejectedNotification::class,
                Notifications\AdminCreatedJobNotification::class,
            ],
        ],

        'products_ads' => [
            'label' => 'Products and ads',
            'description' => 'Review decisions on your products and updates on your boost campaigns',
            'audience' => 'industry',
            'channels' => ['in_app' => true, 'push' => true, 'email' => true],
            'notifications' => [
                Notifications\ProductStatusUpdatedNotification::class,
                Notifications\ProductRejectedNotification::class,
                Notifications\CampaignActivatedNotification::class,
                Notifications\CampaignAutoExpiredNotification::class,
                Notifications\CampaignPauseReminderNotification::class,
            ],
        ],

        'job_alerts' => [
            'label' => 'New jobs in your field',
            'description' => 'New openings that match your job preferences or field, in your Monday email',
            'audience' => 'all',
            'profile_field' => 'notify_jobs',
            'channels' => ['email' => true],
            // A section of the weekly digest (weekly_digest below), not an email of its own.
            'notifications' => [],
        ],

        'publication_alerts' => [
            'label' => 'Publications and research',
            'description' => 'New publications in your network, in your Monday email',
            'audience' => 'all',
            'profile_field' => 'notify_publications',
            'channels' => ['email' => true],
            'notifications' => [],
        ],

        'program_updates' => [
            'label' => 'Programs and residencies',
            'description' => 'Academic programs and medical residencies added in your state, in your Monday email',
            'audience' => 'all',
            'profile_field' => 'notify_residency',
            'channels' => ['email' => true],
            'notifications' => [],
        ],

        'offers' => [
            'label' => 'Premium features and offers',
            'description' => 'Mind Unite membership news and promotions',
            'audience' => 'all',
            'profile_field' => 'notify_offers',
            'channels' => ['email' => true],
            'notifications' => [
                Notifications\OfferAnnouncementNotification::class,
            ],
        ],

        // One email every Monday holding the sections above that the member has on and that
        // have something new. Sending is decided per section (member-alerts:send-weekly), so
        // the email itself is not switched here; its unsubscribe link turns all three off.
        'weekly_digest' => [
            'label' => 'Monday email: new jobs, publications and programs',
            'description' => 'The weekly email holding the three sections above',
            'audience' => 'all',
            'locked' => true,
            'hidden' => true,
            'unsubscribes' => ['job_alerts', 'publication_alerts', 'program_updates'],
            'channels' => ['email' => true],
            'notifications' => [
                Notifications\WeeklyDigestNotification::class,
            ],
        ],

        'account_security' => [
            'label' => 'Account and security',
            'description' => 'Sign-in alerts, verification codes, email changes, billing and account status',
            'audience' => 'all',
            'locked' => true,
            'channels' => ['in_app' => true, 'push' => true, 'email' => true],
            'notifications' => [
                Notifications\NewLoginAlertNotification::class,
                Notifications\RegisterOtpNotification::class,
                Notifications\PasswordOtpNotification::class,
                Notifications\RecoveryOtpNotification::class,
                Notifications\SubscriptionOtpNotification::class,
                Notifications\BoostOtpNotification::class,
                Notifications\EmailChangeConfirmNotification::class,
                Notifications\EmailChangeNoticeNotification::class,
                Notifications\AdminPasswordResetNotification::class,
                Notifications\AccountStatusChangedNotification::class,
                Notifications\AccountDeletionRequestedNotification::class,
                Notifications\AccountDeletionReminderNotification::class,
                Notifications\SubscriptionUpdateNotification::class,
                // Sent by an admin, only to sign-ups that never finished profile setup, who
                // cannot open Settings yet; a switch for it would never apply to anyone.
                Notifications\OnboardingReminderNotification::class,
            ],
        ],

        'trust_safety' => [
            'label' => 'Trust and Safety',
            'description' => 'Decisions on your content, reports and appeals',
            'audience' => 'all',
            'locked' => true,
            'channels' => ['in_app' => true, 'push' => true],
            'notifications' => [
                Notifications\ContentModeratedNotification::class,
                Notifications\PostModeratedNotification::class,
                Notifications\CommentModeratedNotification::class,
                Notifications\GroupModerationNotification::class,
                Notifications\AppealDecidedNotification::class,
                Notifications\ReportOutcomeNotification::class,
            ],
        ],

        'staff' => [
            'label' => 'Staff alerts',
            'description' => 'Admin alerts and contact form mail',
            'audience' => 'all',
            'locked' => true,
            'hidden' => true,
            'channels' => ['in_app' => true, 'push' => true, 'email' => true],
            'notifications' => [
                Notifications\AdminAccountAlertNotification::class,
                Notifications\AdminBillingAlertNotification::class,
                Notifications\AdminModerationAlertNotification::class,
                Notifications\ContactUsNotification::class,
                Notifications\ContactUsAutoResponseNotification::class,
            ],
        ],
    ],

];
