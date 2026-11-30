<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Entities;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use ITHilbert\UserAuth\Infrastructure\Auth\UserModel;

class UserAuthAuditLog extends Model
{
    /**
     * Länge der Textspalten in Zeichen (`string` der Migration).
     */
    private const MAX_ZEICHEN = 255;

    protected $table = 'user_auth_audit_logs';

    protected $fillable = [
        'user_id',
        'email',
        'event',
        'ip_address',
        'user_agent',
    ];

    public function user()
    {
        return $this->belongsTo(app(UserModel::class)->className());
    }

    /**
     * @return Attribute<string|null, string|null>
     */
    protected function userAgent(): Attribute
    {
        return Attribute::make(set: fn (?string $wert): ?string => $this->spaltengerecht($wert));
    }

    /**
     * Enthält auch die eingegebene Kennung gescheiterter Anmeldungen.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $wert): ?string => $this->spaltengerecht($wert));
    }

    /**
     * Der Client wählt diese Werte: zu lange oder ungültig kodierte lehnt die Datenbank ab (Fehler 1406, 1366) (#2580).
     */
    private function spaltengerecht(?string $wert): ?string
    {
        return $wert === null ? null : mb_substr(mb_scrub($wert, 'UTF-8'), 0, self::MAX_ZEICHEN, 'UTF-8');
    }
}
