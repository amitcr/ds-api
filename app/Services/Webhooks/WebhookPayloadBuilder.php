<?php
namespace App\Services\Webhooks;

use App\Models\AssessmentModel;
use App\Models\AssessmentRelationshipModel;
use App\Models\ParticipantModel;
use App\Models\UserMetaModel;
use App\Models\UserModel;
use App\Services\Api\ParticipantSessionsService;
use Carbon\Carbon;

/**
 * Builds the body sent to a webhook for one assessment event:
 *
 *   { id, event, version, occurred_at, data: { <section>: {...}, ... } }
 *
 * The sections in `data` depend on the event (WebhookEvents::SECTIONS); each section is one
 * method here. Dates are ISO 8601 UTC (WordPress stores them in UTC).
 */
class WebhookPayloadBuilder
{
    protected ?ParticipantSessionsService $sessions = null;

    /**
     * @throws ResultUnavailableException When the event needs the result and the scoring engine has none yet.
     */
    public function build(string $event, AssessmentModel $assessment, string $eventId, string $occurredAt): array
    {
        $relationship = AssessmentRelationshipModel::where('assessment_id', $assessment->assessment_id)->first();
        $lang = (!empty($relationship) && !empty($relationship->lang)) ? $relationship->lang : 'en';

        $data = [];
        foreach (WebhookEvents::sections($event) as $section) {
            $data[$section] = match ($section) {
                'assessment'  => $this->assessment($assessment, $lang),
                'participant' => $this->participant($assessment),
                'result'      => $this->result($assessment, $lang),
            };
        }

        return [
            'id'          => $eventId,
            'event'       => $event,
            'version'     => WebhookEvents::VERSION,
            'occurred_at' => $occurredAt,
            'data'        => $data,
        ];
    }

    protected function assessment(AssessmentModel $assessment, string $lang): array
    {
        return [
            'id'                      => (int) $assessment->assessment_id,
            'self_assessment_status'  => $this->nullable($assessment->assessment_status),
            'needs_assessment_status' => $this->nullable($assessment->needs_assessment_status),
            'language'                => $lang,
            'created_at'              => $this->date($assessment->created_at),
            'started_at'              => $this->date($assessment->started_at),
            'completed_at'            => $this->date($assessment->completed_at),
        ];
    }

    /**
     * A temporary (unregistered) participant has generated name and email: none of it is sent,
     * only `registered: false`.
     */
    protected function participant(AssessmentModel $assessment): array
    {
        $participant = ParticipantModel::find($assessment->participant_id);
        $registered  = !empty($participant) && (int) $participant->temp !== 1;

        if (!$registered) {
            return [
                'registered' => false,
                'name'       => null,
                'email'      => null,
                'phone'      => null,
                'company'    => null,
            ];
        }

        $userId = $participant->user_id ?: $assessment->user_id;
        $user   = $userId ? UserModel::find($userId) : null;

        $name = trim(($assessment->first_name ?? '') . ' ' . ($assessment->last_name ?? ''));
        if ($name === '' && $userId) {
            $name = trim($this->meta($userId, 'first_name') . ' ' . $this->meta($userId, 'last_name'));
        }
        if ($name === '' && !empty($user)) {
            $name = (string) $user->display_name;
        }

        return [
            'registered' => true,
            'name'       => $this->nullable($name),
            'email'      => !empty($user) ? $this->nullable($user->user_email) : null,
            'phone'      => $userId ? $this->nullable($this->meta($userId, 'user_phone')) : null,
            'company'    => $userId ? $this->nullable($this->meta($userId, 'user_company')) : null,
        ];
    }

    /**
     * Pattern title (in the assessment's language) and the top two temperaments (D/I/S/C).
     * A coach override, when present, replaces them.
     *
     * @throws ResultUnavailableException
     */
    protected function result(AssessmentModel $assessment, string $lang): array
    {
        if (empty($assessment->session_id)) {
            throw new ResultUnavailableException('Assessment ' . $assessment->assessment_id . ' has no scoring session.');
        }

        $this->sessions ??= new ParticipantSessionsService();
        try {
            $summary = $this->sessions->setLang($lang)->getResultSummary($assessment->session_id);
        } catch (\Throwable $e) {
            throw new ResultUnavailableException('Scoring engine error for assessment ' . $assessment->assessment_id . ': ' . $e->getMessage());
        }
        if (empty($summary)) {
            throw new ResultUnavailableException('No scoring result yet for assessment ' . $assessment->assessment_id . '.');
        }

        $patternTitle = $summary->preferencePatternTitle ?? '';
        $ranked       = $summary->preferenceRankedTemperaments ?? [];

        if (!empty($summary->coachOverrides)) {
            $override     = $summary->coachOverrides[0];
            $patternTitle = $override->patternTitle ?? $patternTitle;
            $ranked       = !empty($override->rankedTemperaments) ? $override->rankedTemperaments : $ranked;
        }

        return [
            'pattern_title'      => $this->nullable($patternTitle),
            'first_temperament'  => $this->nullable($ranked[0] ?? ''),
            'second_temperament' => $this->nullable($ranked[1] ?? ''),
        ];
    }

    protected function meta(int $userId, string $key): string
    {
        $row = UserMetaModel::where('user_id', $userId)->where('meta_key', $key)->first();
        return !empty($row) ? trim((string) $row->meta_value) : '';
    }

    protected function nullable($value): ?string
    {
        $value = is_string($value) ? trim($value) : $value;
        return ($value === null || $value === '') ? null : (string) $value;
    }

    protected function date($value): ?string
    {
        if (empty($value) || str_starts_with((string) $value, '0000')) {
            return null;
        }
        try {
            return Carbon::parse((string) $value, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable $e) {
            return null;
        }
    }
}
