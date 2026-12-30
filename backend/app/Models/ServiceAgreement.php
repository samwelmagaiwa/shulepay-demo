<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A school's signed service agreement. Lives in the central database whichever school is active.
 *
 * The signature is an HMAC over the document hash, the signer, the time and the reference, keyed
 * with the application key, so a changed document or a forged row can be detected later.
 */
class ServiceAgreement extends Model
{
    public const SUBMITTED = 'submitted';

    public const ACCEPTED = 'accepted';

    public const ACTIVE = 'active';

    public const REJECTED = 'rejected';

    protected $connection = 'mysql';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'signed_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'countersigned_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** Canonical form of the document, so the same content always hashes the same. */
    public static function hashContent(array $content): string
    {
        return hash('sha256', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function sign(string $contentHash, int $userId, string $signedAtIso, string $reference): string
    {
        return hash_hmac('sha256', implode('|', [$contentHash, $userId, $signedAtIso, $reference]), (string) config('app.key'));
    }

    /** The platform's signature, bound to the school's signature so neither can be swapped out. */
    public static function countersign(string $signatureHash, int $userId, string $signedAtIso, string $reference): string
    {
        return hash_hmac('sha256', implode('|', ['countersign', $signatureHash, $userId, $signedAtIso, $reference]), (string) config('app.key'));
    }

    /** Signed by the platform as well — the only state in which the school may print it. */
    public function isCountersigned(): bool
    {
        return $this->countersigned_at !== null
            && $this->countersign_hash !== null
            && in_array($this->status, [self::ACCEPTED, self::ACTIVE], true);
    }

    /** null when not countersigned yet; otherwise whether the platform's signature still matches. */
    public function countersignatureValid(): ?bool
    {
        if ($this->countersigned_at === null || $this->countersign_hash === null) {
            return null;
        }

        return hash_equals(
            $this->countersign_hash,
            self::countersign((string) $this->signature_hash, (int) $this->countersigned_by, $this->countersigned_at->toIso8601String(), (string) $this->reference),
        );
    }

    public function contentDocument(): array
    {
        return json_decode($this->content, true) ?: [];
    }

    /** @return array{content: bool, signature: bool} whether the stored proof still matches the stored document */
    public function integrity(): array
    {
        $contentOk = hash_equals($this->content_hash, self::hashContent($this->contentDocument()));
        $signatureOk = hash_equals(
            $this->signature_hash,
            self::sign($this->content_hash, (int) $this->signed_by, $this->signed_at->toIso8601String(), (string) $this->reference),
        );

        return ['content' => $contentOk, 'signature' => $signatureOk];
    }

    /** Whether this school has an agreement the platform has accepted (so activation may proceed). */
    public static function coversActivation(School $school): bool
    {
        return static::where('school_id', $school->id)->whereIn('status', [self::ACCEPTED, self::ACTIVE])->exists();
    }
}
