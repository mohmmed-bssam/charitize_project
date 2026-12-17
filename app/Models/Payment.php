<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    //

    protected $guarded=[];

    /** Only donations whose money has actually arrived. */
    public function scopeCompleted($query){
        return $query->where('status', 'completed');
    }

    public function donor(){
        return $this->belongsTo(User::class,'user_id')->withDefault();
    }
    public function case(){
        return $this->belongsTo(Cause::class,'cause_id')->withDefault();
    }


}