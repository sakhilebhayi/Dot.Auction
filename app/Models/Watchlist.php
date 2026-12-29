<?php

namespace App\Models;

use App\Models\Concerns\HasUserScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Eloquent model for the `watchlists` table (buyer interest tracking).
 * The table has existed since the original auction schema migration, but
 * had no model class — added here so the buyer-facing watchlist toggle
 * (platform-loop pass) has something to query/create against.
 *
 * A watchlist is genuinely private to the owning user — unlike Auction/
 * Bid, there is no legitimate reason for one user's query to ever surface
 * another user's watchlist rows. HasUserScope applies a global scope so
 * that holds structurally, not just by convention (every existing call
 * site already remembered to add where('user_id', auth()->id()), but a
 * future one might not).
 */
class Watchlist extends Model
{
    use HasUserScope;

    /**
     * The table's key is the composite (user_id, auction_id) and it has no `id`
     * column. Without this, Eloquent's insert asks the database to RETURN "id",
     * which PostgreSQL (production) rejects: adding a watch failed there while
     * passing on SQLite.
     */
    public $incrementing = false;

    protected $fillable = ['user_id', 'auction_id'];

    protected $casts = ['ending_soon_notified_at' => 'datetime'];

    /**
     * Watched once, however many screens press at the same moment. Another screen can add the watch and take it away again between this one's two
     * looks at it; then this one simply adds it.
     */
    public static function watch(int $userId, int $auctionId): self
    {
        return retry(3, fn (): self => self::createOrFirst(['user_id' => $userId, 'auction_id' => $auctionId]), when: fn (Throwable $e): bool => $e instanceof UniqueConstraintViolationException);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Auction, $this>
     */
    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class);
    }
}
