<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class Setting extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'value',
        'group',
        'is_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'is_encrypted' => 'boolean',
        ];
    }

    public function getValueAttribute($val): mixed
    {
        if ($this->is_encrypted && $val) {
            try {
                return Crypt::decryptString($val);
            } catch (\Exception $e) {
                return $val;
            }
        }
        return $val;
    }

    public function setValueAttribute($val): void
    {
        if ($this->is_encrypted && $val) {
            $this->attributes['value'] = Crypt::encryptString($val);
        } else {
            $this->attributes['value'] = $val;
        }
    }
}
