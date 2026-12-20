<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Link extends Model
{
    protected $table = 'connector_links';
    protected $guarded = ['id'];
    protected $hidden = ['secret'];
    protected $casts = [
        'secret' => 'encrypted', 'managed' => 'array', 'synced_at' => 'datetime',
        'failed' => 'boolean', 'removing' => 'boolean',
    ];

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
