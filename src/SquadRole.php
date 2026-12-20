<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Database\Eloquent\Model;

class SquadRole extends Model
{
    protected $table = 'connector_squad_roles';
    protected $guarded = ['id'];
    public $timestamps = false;
}
