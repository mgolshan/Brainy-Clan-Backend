<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Chat\Models\ChatMessage;
use App\Modules\Chat\Models\ChatMessageReaction;
use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Core\Support\Iso;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Goals\Models\GoalPlan;
use App\Modules\Goals\Models\GoalPlanMember;
use App\Modules\Identity\Models\Consent;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\OnboardingProgress;
use App\Modules\Identity\Models\SocialAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Play\Models\PlaySession;
use App\Modules\Policy\PolicyResolver;
use App\Modules\Scoring\Models\PointEntry;
use App\Modules\Support\Models\SupportMessage;
use App\Modules\Support\Models\SupportMessageReply;

/**
 * `GET /me/export` (right of access: PIPEDA, Quebec Law 25, GDPR-style): everything we hold about
 * the user, as plain data. Never includes secrets: no password hash, no API/push tokens, no Apple
 * refresh tokens, no IP hashes, no profile PINs or shared device keys. A fixed number of queries however much history there is.
 */
class ExportUserData
{
    public function __construct(private readonly PolicyResolver $policy) {}

    /**
     * Children get 403 `forbidden`: their parent asks support for an export.
     *
     * @return array<string, mixed>
     */
    public function handle(User $user): array
    {
        if ($this->policy->isChildUser($user)) {
            throw ApiException::forbidden('Ask your parent to request a copy of your data.');
        }

        return $this->build($user);
    }

    /**
     * The export itself, without the child check: also used by the staff "Start data export"
     * action, which mails a child's export to the family owner (`SendChildDataExport`).
     *
     * @return array<string, mixed>
     */
    public function build(User $user): array
    {
        $memberships = FamilyMember::query()
            ->where('user_id', $user->id)
            ->with('family:id,name,timezone,country_code,tier')
            ->orderBy('id')
            ->get();
        $memberIds = $memberships->pluck('id')->all();

        $preferences = NotificationPreference::query()->whereIn('family_member_id', $memberIds)->get()->keyBy('family_member_id');

        // Shared devices the user turned on (shown for admin memberships; never the device key).
        $sharedDevices = SharedDevice::query()
            ->whereIn('created_by_member_id', $memberIds)
            ->orderBy('id')
            ->get(['id', 'created_by_member_id', 'name', 'platform', 'created_at'])
            ->groupBy('created_by_member_id');

        $pointEntries = PointEntry::query()
            ->whereIn('member_id', $memberIds)
            ->orderBy('id')
            ->get(['id', 'member_id', 'category_id', 'play_session_id', 'amount', 'reason', 'created_at']);

        $sessions = PlaySession::query()
            ->whereIn('member_id', $memberIds)
            ->with('category:id,slug')
            ->orderBy('id')
            ->get();

        $goalPlans = GoalPlan::query()
            ->withTrashed()
            ->whereHas('planMembers', fn ($query) => $query->whereIn('member_id', $memberIds))
            ->with(['planMembers' => fn ($query) => $query->whereIn('member_id', $memberIds)])
            ->orderBy('id')
            ->get();

        // The user's own family chat messages that still exist (not deleted, not past retention yet).
        $chatMessages = ChatMessage::query()
            ->whereIn('family_member_id', $memberIds)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', 'family_id', 'family_member_id', 'body', 'created_at']);

        // The user's own chat reactions that still exist.
        $chatReactions = ChatMessageReaction::query()
            ->whereIn('member_id', $memberIds)
            ->orderBy('id')
            ->get(['id', 'chat_message_id', 'key', 'created_at']);

        // Messages the user sent to support from the app, with the staff replies (text and time only).
        $supportMessages = SupportMessage::query()
            ->where('user_id', $user->id)
            ->with(['replies' => fn ($query) => $query->select(['id', 'support_message_id', 'body', 'sent_at'])])
            ->orderBy('id')
            ->get();

        $consents = Consent::query()->where('user_id', $user->id)->orderBy('id')->get();
        $devices = Device::query()->where('user_id', $user->id)->orderBy('id')->get();
        $socialAccounts = SocialAccount::query()->where('user_id', $user->id)->orderBy('id')->get();
        $onboarding = OnboardingProgress::query()->where('user_id', $user->id)->first();

        return [
            'exported_at' => Iso::format(now()),
            'user' => [
                'id' => $user->id,
                'display_name' => $user->display_name,
                'avatar' => $user->avatar,
                'email' => $user->email,
                'has_password' => $user->password !== null,
                'birth_year' => $user->birth_year,
                'birth_month' => $user->birth_month,
                'locale' => $user->locale,
                'created_at' => Iso::format($user->created_at),
            ],
            'memberships' => $memberships->map(function (FamilyMember $member) use ($preferences, $sharedDevices): array {
                $preference = $preferences->get($member->id);
                $sharedDeviceRows = $member->isAdmin() ? [
                    'shared_devices' => collect($sharedDevices->get($member->id, []))->map(fn (SharedDevice $device): array => [
                        'name' => $device->name,
                        'platform' => $device->platform,
                        'created_at' => Iso::format($device->created_at),
                    ])->values()->all(),
                ] : [];

                return [
                    'id' => $member->id,
                    'family' => [
                        'id' => $member->family->id,
                        'name' => $member->family->name,
                        'timezone' => $member->family->timezone,
                        'country_code' => $member->family->country_code,
                        'tier' => $member->family->tier,
                    ],
                    'role' => $member->role,
                    'nickname' => $member->nickname,
                    'status' => $member->status,
                    'difficulty_override' => $member->difficulty_override,
                    'accessibility' => $member->accessibility,
                    'notification_preferences' => $preference instanceof NotificationPreference ? [
                        'types' => $preference->types,
                        'quiet_from' => $preference->quiet_from,
                        'quiet_to' => $preference->quiet_to,
                        'reminder_time' => $preference->reminder_time,
                    ] : null,
                    'joined_at' => Iso::format($member->joined_at),
                    // Whether a profile PIN is set (never the PIN or its hash).
                    'pin_set' => $member->hasPin(),
                    ...$sharedDeviceRows,
                ];
            })->values()->all(),
            'point_entries' => $pointEntries->map(fn (PointEntry $entry): array => [
                'id' => $entry->id,
                'member_id' => $entry->member_id,
                'category_id' => $entry->category_id,
                'play_session_id' => $entry->play_session_id,
                'amount' => $entry->amount,
                'reason' => $entry->reason,
                'created_at' => Iso::format($entry->created_at),
            ])->values()->all(),
            'sessions' => $sessions->map(fn (PlaySession $session): array => [
                'id' => $session->id,
                'member_id' => $session->member_id,
                'category' => $session->category?->slug,
                'status' => $session->status,
                'points' => $session->points,
                'target_points' => $session->target_points,
                'mistakes' => $session->mistakes,
                'second_chances_used' => $session->second_chances_used,
                'started_at' => Iso::format($session->started_at),
                'completed_at' => Iso::format($session->completed_at),
            ])->values()->all(),
            'goals' => $goalPlans->map(fn (GoalPlan $plan): array => [
                'id' => $plan->id,
                'name' => $plan->name,
                'mode' => $plan->mode,
                'period_type' => $plan->period_type,
                'target_points' => $plan->target_points,
                'reward_text' => $plan->reward_text,
                'starts_on' => $plan->starts_on->toDateString(),
                'ends_on' => $plan->ends_on?->toDateString(),
                'deleted' => $plan->deleted_at !== null,
                'participation' => $plan->planMembers->map(fn (GoalPlanMember $planMember): array => [
                    'member_id' => $planMember->member_id,
                    'target_override' => $planMember->target_override,
                ])->values()->all(),
            ])->values()->all(),
            'chat_messages' => $chatMessages->map(fn (ChatMessage $message): array => [
                'id' => $message->id,
                'family_id' => $message->family_id,
                'member_id' => $message->family_member_id,
                'body' => $message->body,
                'created_at' => Iso::format($message->created_at),
            ])->values()->all(),
            'chat_reactions' => $chatReactions->map(fn (ChatMessageReaction $reaction): array => [
                'message_id' => $reaction->chat_message_id,
                'key' => $reaction->key,
                'created_at' => Iso::format($reaction->created_at),
            ])->values()->all(),
            'support_messages' => $supportMessages->map(fn (SupportMessage $message): array => [
                'id' => $message->id,
                'topic' => $message->topic,
                'message' => $message->message,
                'status' => $message->apiStatus(),
                'app_version' => $message->app_version,
                'platform' => $message->platform,
                'device' => $message->device,
                'created_at' => Iso::format($message->created_at),
                'answered_at' => Iso::format($message->answered_at),
                'closed_at' => Iso::format($message->closed_at),
                'replies' => $message->replies->map(fn (SupportMessageReply $reply): array => [
                    'body' => $reply->body,
                    'sent_at' => Iso::format($reply->sent_at),
                ])->values()->all(),
            ])->values()->all(),
            'consents' => $consents->map(fn (Consent $consent): array => [
                'type' => $consent->type,
                'version' => $consent->version,
                'subject_member_id' => $consent->subject_member_id,
                'accepted_at' => Iso::format($consent->accepted_at),
            ])->values()->all(),
            'devices' => $devices->map(fn (Device $device): array => [
                'name' => $device->name,
                'platform' => $device->platform,
                'app_version' => $device->app_version,
                'has_push_token' => $device->push_token !== null,
                'last_seen_at' => Iso::format($device->last_seen_at),
                'created_at' => Iso::format($device->created_at),
            ])->values()->all(),
            'social_accounts' => $socialAccounts->map(fn (SocialAccount $account): array => [
                'provider' => $account->provider,
                'email' => $account->email,
                'linked_at' => Iso::format($account->linked_at),
            ])->values()->all(),
            // Onboarding (FTUE): the steps done (key → first done_at) and when the checklist was hidden.
            'onboarding' => $onboarding instanceof OnboardingProgress ? [
                'steps' => (object) $onboarding->steps,
                'dismissed_at' => Iso::format($onboarding->dismissed_at),
            ] : null,
        ];
    }
}
