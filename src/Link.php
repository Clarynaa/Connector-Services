<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Link extends Model
{
    // A hold suppresses removals without re-granting roles taken away by an administrator.
    public array $held = [];

    public function actionable(): array
    {
        return array_values(array_diff($this->managed, $this->held));
    }

    protected $table = 'connector_links';
    protected $guarded = ['id'];
    protected $hidden = ['secret'];
    protected $casts = [
        'losses' => 'array', 'secret' => 'encrypted', 'managed' => 'array', 'synced_at' => 'datetime',
        'failed' => 'boolean', 'removing' => 'boolean',
    ];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
