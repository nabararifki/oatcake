<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BroadcastMessageRecipient extends Model
{
    use BelongsToCompany, HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DELIVERED = 'delivered';

    public const DELIVERY_IMMEDIATE = 'immediate';

    public const DELIVERY_FALLBACK_IMMEDIATE = 'fallback_immediate';

    public const DELIVERY_TRIGGERED_CLOCK_IN = 'triggered_clock_in';

    public const DELIVERY_TRIGGERED_CLOCK_OUT = 'triggered_clock_out';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'broadcast_message_id',
        'company_id',
        'user_id',
        'status',
        'delivery_mode',
        'user_notification_id',
        'delivered_at',
        'read_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }

    /**
     * Get the parent broadcast message.
     */
    public function broadcastMessage(): BelongsTo
    {
        return $this->belongsTo(BroadcastMessage::class);
    }

    /**
     * Get the owning company.
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the recipient user.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the linked in-app notification once delivered.
     */
    public function userNotification(): BelongsTo
    {
        return $this->belongsTo(UserNotification::class);
    }
}
