<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class FoodLevel extends Model
{
    use HasFactory;

    // =================================================
    // CALIBRATION - IMPORTANTE! I-ADJUST MO ITO:
    // =================================================
    // Tingnan mo ang ARDUINO Serial Monitor at itala ang
    // "Distance: X cm" sa dalawang sitwasyon:
    //
    //  1. PUNO ang lalyan (full)   -> tandaan ang reading ng sensor
    //  2. WALANG LAMAN (empty)     -> tandaan ang reading ng sensor
    //
    // Halimbawa: kung full = 5cm, empty = 45cm:
    const FULL_DISTANCE_CM  = 5;   // <-- DISTANCE kapag PUNO (may pagkain)
    const EMPTY_DISTANCE_CM = 45;  // <-- DISTANCE kapag WALANG LAMAN (ibaba)

    // =================================================
    // HARDCODED FOOD LEVEL
    // =================================================
    // Hindi na nagre-respond ang WEMOS/ultrasonic sensor, kaya manual
    // nating binabawasan ang level: 100% baseline, -10% kada feeding.
    // I-set sa false kapag gumana na ulit ang sensor.
    const HARDCODED_MODE             = true;
    const BASELINE_LEVEL             = 100;
    const FEED_CONSUMPTION_PERCENT   = 10;

    // Sentinel value for the distance column so we can tell that the stored
    // level already belongs to hardcoded mode (and must not be reset again).
    const HARDCODED_DISTANCE_MARKER  = -1;

    protected $fillable = [
        'level',
        'distance',
        'status',
        'last_updated',
    ];

    protected $casts = [
        'last_updated' => 'datetime',
    ];

    /**
     * Hardcoded mode ba? Kapag true, ang sensor updates ay binabalewala
     * at ang level ay galing lang sa feeding deduction.
     */
    public static function hardcodedModeEnabled(): bool
    {
        return self::HARDCODED_MODE;
    }

    /**
     * Get the current food level (singleton pattern - only one record)
     */
    public static function getCurrent(): self
    {
        $record = self::first();
        if (!$record) {
            // Return baseline record without saving to database
            return new self([
                'level' => self::hardcodedModeEnabled() ? self::BASELINE_LEVEL : 0,
                'status' => self::hardcodedModeEnabled() ? 'normal' : 'empty',
                'last_updated' => null,
            ]);
        }

        // In hardcoded mode, any record that was not written by the hardcoded
        // logic (old ultrasonic value, seeder value, etc.) is reset to the
        // 100% baseline exactly once, then tracked by the sentinel distance.
        if (
            self::hardcodedModeEnabled()
            && (int) $record->distance !== self::HARDCODED_DISTANCE_MARKER
        ) {
            return self::storeLevel(self::BASELINE_LEVEL);
        }

        return $record;
    }

    /**
     * Bawas ng 10% kada matagumpay na feeding (manual o scheduled).
     */
    public static function consumeForFeeding(int $percent = self::FEED_CONSUMPTION_PERCENT): self
    {
        // Tests sometimes run without the food_levels table; just no-op.
        if (!Schema::hasTable('food_levels')) {
            return new self([
                'level' => self::BASELINE_LEVEL,
                'status' => 'normal',
                'last_updated' => null,
            ]);
        }

        $current = self::getCurrent();
        $level = $current->exists ? (int) $current->level : self::BASELINE_LEVEL;

        return self::storeLevel($level - max(0, $percent));
    }

    /**
     * Save the level and keep status in sync.
     */
    private static function storeLevel(int $level): self
    {
        $level = max(0, min(100, $level));

        $status = 'normal';
        if ($level <= 0) {
            $status = 'empty';
        } elseif ($level <= 10) {
            $status = 'low';
        }

        $data = [
            'level' => $level,
            'distance' => self::hardcodedModeEnabled()
                ? self::HARDCODED_DISTANCE_MARKER
                : null,
            'status' => $status,
            'last_updated' => now(),
        ];

        $foodLevel = self::first();
        if ($foodLevel) {
            $foodLevel->update($data);
            return $foodLevel;
        }

        return self::create($data);
    }

    /**
     * Update food level from sensor
     */
    public static function updateFromSensor(int $distance): self
    {
        // Convert distance to percentage using calibration constants.
        // PUNO (full)    = small distance  -> 100%
        // WALANG LAMAN   = large distance  -> 0%
        $full  = self::FULL_DISTANCE_CM;
        $empty = self::EMPTY_DISTANCE_CM;

        // Guard against invalid calibration
        if ($empty <= $full) {
            $empty = $full + 1;
        }

        $level = 0;
        if ($distance <= $full) {
            $level = 100;
        } elseif ($distance >= $empty) {
            $level = 0;
        } else {
            $level = (int)round((($empty - $distance) / ($empty - $full)) * 100);
        }

        $level = max(0, min(100, $level));

        $status = 'normal';
        if ($level <= 0) {
            $status = 'empty';
        } elseif ($level <= 10) {
            $status = 'low';
        }

        $foodLevel = self::getCurrent();
        $data = [
            'level' => $level,
            'distance' => $distance,
            'status' => $status,
            'last_updated' => now(),
        ];

        if ($foodLevel->exists) {
            $foodLevel->update($data);
        } else {
            $foodLevel = self::create($data);
        }

        return $foodLevel;
    }

    /**
     * Update food level direkta mula sa ultrasonic firmware (PERCENTAGE).
     * Ang IDE/firmware na mismo ang nagde-decide kung ilang % ang laman.
     * Kapag walang nadedetect ang sensor -> nagpapadala ng 0%.
     */
    public static function updateFromLevel(int $level): self
    {
        $level = max(0, min(100, $level));

        $status = 'normal';
        if ($level <= 0) {
            $status = 'empty';
        } elseif ($level <= 10) {
            $status = 'low';
        }

        $foodLevel = self::getCurrent();
        $data = [
            'level' => $level,
            'distance' => null,
            'status' => $status,
            'last_updated' => now(),
        ];

        if ($foodLevel->exists) {
            $foodLevel->update($data);
        } else {
            $foodLevel = self::create($data);
        }

        return $foodLevel;
    }

    /**
     * Update food presence from buzzer detection.
     * Buzzer input does not change the percentage level.
     */
    public static function updateFromBuzzer(bool $detected): self
    {
        $foodLevel = self::getCurrent();

        $status = $detected ? 'normal' : 'empty';
        $data = [
            'status' => $status,
            'last_updated' => now(),
        ];

        if ($foodLevel->exists) {
            $foodLevel->update($data);
        } else {
            $foodLevel = self::create($data);
        }

        return $foodLevel;
    }

    /**
     * Check if food is available for feeding
     */
    public static function canFeed(): bool
    {
        $current = self::getCurrent();
        return $current->level > 10; // Can feed if more than 10%
    }

    /**
     * Get status message
     */
    public function getStatusMessage(): string
    {
        return match($this->status) {
            'empty' => 'Food container is empty! Please refill the food container.',
            'low' => 'Food level is low! Please refill the food container.',
            default => 'Sufficient food available.',
        };
    }

}
