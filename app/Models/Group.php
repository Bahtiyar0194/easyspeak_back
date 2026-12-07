<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Group extends Model
{
    use HasFactory;
    protected $table = 'groups';
    protected $primaryKey = 'group_id';

    // Код ссылки-приглашения отдаётся только персоналу (GroupInvite::canManage)
    protected $hidden = ['invite_token'];
}
