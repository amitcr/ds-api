<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Referral rows written by Plugin 2 when a visitor arrives through a participant's shared link.
 */
class ReferralModel extends BaseModel
{
    protected $table = 'affcp_wp_referrals'; // NO prefix here! (note the historical _wp_ segment)
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'participant_id',
        'assessment_id',
        'referred_by',
        'referred_user_id',
        'coupon_id',
        'created_datetime',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(AssessmentModel::class, 'assessment_id', 'assessment_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(ParticipantModel::class, 'participant_id', 'participant_id');
    }
}
