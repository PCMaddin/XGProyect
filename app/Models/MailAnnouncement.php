<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An announcement to all players by mail, and how far it is sent.
 *
 * @property int      $id
 * @property string   $subject
 * @property string   $text
 * @property int      $to_user_id
 * @property int      $last_user_id
 * @property int      $total
 * @property int      $sent
 * @property int      $failed
 * @property int      $tries
 * @property string   $status
 * @property int      $created_at
 * @property int|null $finished_at
 */
class MailAnnouncement extends Model
{
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    public $timestamps = false;

    protected $table = 'mail_announcements';

    protected $guarded = ['id'];

    protected $casts = [
        'id' => 'integer', 'to_user_id' => 'integer', 'last_user_id' => 'integer', 'total' => 'integer', 'sent' => 'integer',
        'failed' => 'integer', 'tries' => 'integer', 'created_at' => 'integer', 'finished_at' => 'integer',
    ];
}
