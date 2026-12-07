<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscriber extends Model
{
    use HasFactory;

    public const SALUTATIONS = ['Frau', 'Herr', 'Neutral'];

    protected $fillable = [
        'salutation',
        'first_name',
        'last_name',
        'email',
        'company_id',
        'activation_code',
        'unsubscribe_token',
        'activated_ip',
        'activated_at'
    ];


    protected $casts = [
        'activated_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }


}
