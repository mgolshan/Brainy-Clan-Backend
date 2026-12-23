<?php

namespace App\Modules\Core\Docs;

/**
 * The contract's error codes and their HTTP status (mirrors the table in docs/API.md).
 */
final class ErrorCodes
{
    /**
     * @var array<string, array{status: int, meaning: string}>
     */
    public const array ALL = [
        'ssv_signature_invalid' => ['status' => 400, 'meaning' => 'AdMob server-side verification callback with a missing or bad signature'],
        'validation_failed' => ['status' => 422, 'meaning' => 'Field errors in `errors`'],
        'unauthenticated' => ['status' => 401, 'meaning' => 'Missing/invalid token'],
        'invalid_credentials' => ['status' => 401, 'meaning' => 'Wrong email/password'],
        'social_token_invalid' => ['status' => 401, 'meaning' => 'Google/Facebook token could not be verified'],
        'forbidden' => ['status' => 403, 'meaning' => 'Not allowed (e.g. non-admin calling an admin endpoint)'],
        'member_limit_reached' => ['status' => 403, 'meaning' => 'Tier member limit reached'],
        'adult_limit_reached' => ['status' => 403, 'meaning' => 'Tier adult-seat limit reached (Classroom: 2 adults)'],
        'owner_too_young' => ['status' => 403, 'meaning' => 'Too young to own this: a family (any plan) needs 18+ (`family.owner_min_age`; a Classroom also checks `classroom.owner_min_age`, 18); body has `min_age`'],
        'category_not_allowed' => ['status' => 403, 'meaning' => 'Category outside tier/age policy'],
        'second_chance_unavailable' => ['status' => 403, 'meaning' => 'No second chance of that method left / allowed'],
        'goal_limit_reached' => ['status' => 403, 'meaning' => 'Tier limit on active goal plans reached'],
        'world_locked' => ['status' => 403, 'meaning' => 'That theme world isn\'t unlocked for this member (see `GET /me/worlds`)'],
        'chat_disabled' => ['status' => 403, 'meaning' => 'A family admin turned off chat for this member'],
        'chat_read_only' => ['status' => 403, 'meaning' => 'Chat is in announcements mode; only family admins post'],
        'chat_off' => ['status' => 403, 'meaning' => 'A family admin turned the family chat off (Classroom chat mode)'],
        'plan_required' => ['status' => 403, 'meaning' => 'The feature needs a different plan (e.g. chat modes need Classroom)'],
        'not_found' => ['status' => 404, 'meaning' => 'Not found'],
        'no_family' => ['status' => 409, 'meaning' => 'Endpoint needs a family membership and the user has none'],
        'already_in_family' => ['status' => 409, 'meaning' => 'User already belongs to a family'],
        'classroom_consent_required' => ['status' => 409, 'meaning' => 'A teacher must accept the Classroom consent statement first (`POST /family/classroom/consent`)'],
        'social_account_taken' => ['status' => 409, 'meaning' => 'That Google/Facebook account is linked to another user'],
        'last_sign_in_method' => ['status' => 409, 'meaning' => 'Can\'t unlink the only way this user can sign in'],
        'family_owner_cannot_leave' => ['status' => 409, 'meaning' => 'The family owner must delete the family (or be its only member) to delete their account'],
        'session_not_active' => ['status' => 409, 'meaning' => 'Play session is not in a state that allows this action'],
        'warmup_unavailable' => ['status' => 409, 'meaning' => 'Warm-up game not available: first game already done, or no warm-up content fits the member (see Play → "Warm-up game")'],
        'item_already_answered' => ['status' => 409, 'meaning' => 'Session item was already answered'],
        'ad_reward_pending' => ['status' => 409, 'meaning' => 'Rewarded-ad callback not received yet — retry shortly'],
        'subscription_exists' => ['status' => 409, 'meaning' => 'The family already has an active plan (store or web)'],
        'referral_code_locked' => ['status' => 409, 'meaning' => 'The family\'s referral code is already set or it already paid'],
        'referral_code_invalid' => ['status' => 422, 'meaning' => 'Unknown or inactive referral code'],
        'web_checkout_unavailable' => ['status' => 503, 'meaning' => 'Web checkout (Paddle) is not configured'],
        'invite_invalid' => ['status' => 422, 'meaning' => 'Invite code unknown, used or expired'],
        'sign_in_code_invalid' => ['status' => 422, 'meaning' => 'Sign-in code unknown, used or expired'],
        'social_signup_incomplete' => ['status' => 422, 'meaning' => 'New social account: birth year/month needed (adult check)'],
        'app_update_required' => ['status' => 426, 'meaning' => 'App older than `min_app_version`'],
        'rate_limited' => ['status' => 429, 'meaning' => 'Too many requests'],
        'login_locked' => ['status' => 429, 'meaning' => 'Too many failed sign-in attempts; body has `retry_after` (seconds), also sent as the `Retry-After` header'],
        'pin_incorrect' => ['status' => 422, 'meaning' => 'Wrong profile PIN; body has `attempts_left` (see "Shared devices and profile PINs")'],
        'pin_locked' => ['status' => 429, 'meaning' => 'Too many wrong PINs for that member (or that shared device); body has `retry_after` (seconds), also sent as the `Retry-After` header'],
        'pin_setup_required' => ['status' => 409, 'meaning' => 'That member needs a PIN first (shared device switch, or turning a device into a shared device)'],
        'pin_setup_unavailable' => ['status' => 409, 'meaning' => 'That profile can\'t be set up with a teacher\'s PIN'],
        'pin_managed_by_admin' => ['status' => 403, 'meaning' => 'A family admin manages this child\'s or teen\'s PIN'],
        'pin_managed_by_member' => ['status' => 403, 'meaning' => 'Classroom students set their own PIN; a teacher can only clear it'],
        'shared_device_invalid' => ['status' => 401, 'meaning' => 'Unknown or turned-off shared device key'],
        'shared_device_limit_reached' => ['status' => 403, 'meaning' => 'Tier limit on shared devices reached (`shared_devices.max`)'],
        'already_shared_device' => ['status' => 409, 'meaning' => 'This device is already a shared device'],
        'round_content_unavailable' => ['status' => 409, 'meaning' => 'No family-round questions fit that player (body has `member_id`)'],
        'round_turn_mismatch' => ['status' => 409, 'meaning' => 'That family-round item is not the current turn'],
        'round_not_active' => ['status' => 409, 'meaning' => 'The family round is completed or abandoned'],
        'lesson_locked' => ['status' => 403, 'meaning' => 'That Watch & Learn lesson is beyond the plan\'s lesson limits; body has `lesson`'],
    ];

    public static function status(string $code): int
    {
        return self::ALL[$code]['status'] ?? 500;
    }
}
