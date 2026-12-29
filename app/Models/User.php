<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\Auctions\AccountEraser;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property bool $is_platform_operator
 */
class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasTeams;
    use Notifiable;
    use TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_platform_operator' => 'boolean',
        ];
    }

    /** The account with this address, whatever the capitals. Letter for letter otherwise: the database may treat e and é as one. */
    public static function whoHasTheAddress(string $email): ?self
    {
        $email = mb_strtolower(trim($email));

        return self::query()->whereRaw('lower(email) = ?', [$email])->get()->first(fn (self $user): bool => mb_strtolower($user->email) === $email);
    }

    /**
     * Platform operators run the Auction deployment itself (the payment-operations pages). This is
     * deliberately unrelated to any team role or to who sells or bids. Not mass assignable: it is
     * only ever set by `php artisan auction:operator`.
     */
    public function isPlatformOperator(): bool
    {
        return $this->is_platform_operator === true;
    }

    /**
     * A person who deleted their account: the row stays (their bids, auctions and settlements belong to other people
     * too) but holds no personal data. See AccountEraser.
     */
    public function isAnonymised(): bool
    {
        return str_ends_with(strtolower((string) $this->email), '@'.AccountEraser::PLACEHOLDER_DOMAIN);
    }

    /**
     * How this person appears to other bidders: first name and the initial of the rest ("Sakhile B."), the same
     * masking the bid history shows. Anything that leaves the server for a wider audience than the auction's own
     * parties (a broadcast, for instance) must use this, never the full name.
     */
    public function maskedName(): string
    {
        if ($this->isAnonymised()) {
            return AccountEraser::FORMER_NAME;
        }

        $parts = preg_split('/\s+/u', trim((string) $this->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($parts === []) {
            return 'A bidder';
        }

        $first = $parts[0];

        return count($parts) === 1
            ? $first
            : $first.' '.mb_strtoupper(mb_substr($parts[1], 0, 1)).'.';
    }

    /**
     * Typed copy of the Jetstream relation (same key and model), so static analysis knows what it returns.
     *
     * @return HasMany<Team, $this>
     */
    public function ownedTeams(): HasMany
    {
        return $this->hasMany(Team::class);
    }

    /**
     * Auctions this user is watching (buyer-side interest tracking).
     *
     * @return HasMany<Watchlist, $this>
     */
    public function watchlist(): HasMany
    {
        return $this->hasMany(Watchlist::class);
    }

    /**
     * Bids this user has placed as a bidder.
     *
     * @return HasMany<Bid, $this>
     */
    public function bids(): HasMany
    {
        return $this->hasMany(Bid::class, 'bidder_id');
    }

    /**
     * Auctions this user is selling.
     *
     * @return HasMany<Auction, $this>
     */
    public function auctions(): HasMany
    {
        return $this->hasMany(Auction::class, 'seller_id');
    }
}
