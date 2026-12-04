<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Support\BusinessTime;

class Room extends Model
{
    use HasFactory;

    protected $fillable = [
        'landlord_id',
        'room_number',
        'title',
        'type',
        'capacity',
        'rental_arrangement',
        'description',
        'location',
        'province',
        'province_code',
        'province_type',
        'city_municipality',
        'city_municipality_code',
        'barangay',
        'barangay_code',
        'street_landmark',
        'price',
        'amenities',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'capacity' => 'integer',
            'rental_arrangement' => 'string',
            'amenities' => 'array',
        ];
    }

    public function landlord(): BelongsTo
    {
        return $this->belongsTo(User::class, 'landlord_id');
    }

    public function formattedLocation(): string
    {
        if (! $this->province || ! $this->city_municipality || ! $this->barangay) {
            return (string) ($this->street_landmark ?: $this->location);
        }

        $administrativeArea = $this->province_type === 'independent' ? null : $this->province;

        return collect([$this->street_landmark ?: $this->location, $this->barangay, $this->city_municipality, $administrativeArea])
            ->filter(fn ($part) => filled($part))
            ->implode(', ');
    }

    public function images(): HasMany
    {
        return $this->hasMany(RoomImage::class)->orderBy('sort_order');
    }

    public function availabilityBlocks(): HasMany
    {
        return $this->hasMany(RoomAvailabilityBlock::class)->orderBy('start_date');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(RentalReview::class);
    }

    public function inquiries(): HasMany
    {
        return $this->hasMany(Inquiry::class);
    }

    public function leases(): HasMany
    {
        return $this->hasMany(Lease::class);
    }

    public function activeLease(): HasOne
    {
        return $this->hasOne(Lease::class)->where('status', 'active');
    }

    /** Current occupants only; upcoming or past lease dates are not current occupancy. */
    public function currentLeases(): HasMany
    {
        $today = BusinessTime::date();

        return $this->hasMany(Lease::class)
            ->where('status', 'active')
            ->whereDate('start_date', '<=', $today)
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $today));
    }

    public function pendingOffer(): HasOne
    {
        return $this->hasOne(Inquiry::class)
            ->where('status', Inquiry::APPROVED)
            ->where('offer_expires_at', '>', now())
            ->latestOfMany();
    }

    public function scopeFilter($query, array $filters)
    {
        return $query
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(function ($matches) use ($search) {
                $matches->where('title', 'like', '%'.$search.'%')
                    ->orWhere('room_number', 'like', '%'.$search.'%')
                    ->orWhere('location', 'like', '%'.$search.'%')
                    ->orWhere('province', 'like', '%'.$search.'%')
                    ->orWhere('city_municipality', 'like', '%'.$search.'%')
                    ->orWhere('barangay', 'like', '%'.$search.'%');
            }))
            ->when($filters['location'] ?? null, fn ($q, $location) => $q->where(function ($matches) use ($location) {
                $matches->where('location', 'like', '%'.$location.'%')
                    ->orWhere('province', 'like', '%'.$location.'%')
                    ->orWhere('city_municipality', 'like', '%'.$location.'%')
                    ->orWhere('barangay', 'like', '%'.$location.'%');
            }))
            ->when($filters['min_price'] ?? null, fn ($q, $min) => $q->where('price', '>=', $min))
            ->when($filters['max_price'] ?? null, fn ($q, $max) => $q->where('price', '<=', $max))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($filters['amenity'] ?? null, function ($q, $amenity) {
                $q->whereJsonContains('amenities', $amenity);
            });
    }
}
