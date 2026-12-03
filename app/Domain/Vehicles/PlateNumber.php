<?php

namespace App\Domain\Vehicles;

use App\Enums\PlateRegion;
use App\Exceptions\InvalidPlateNumber;
use Normalizer;
use Stringable;

/**
 * A validated, normalized vehicle plate number: <region>-<code>-<number>,
 * e.g. "አአ-03-A45301" or "ኢት-03-40134". A vehicle identified any other way
 * is entered as "ሌላ-<identifier>" and kept as the identifier alone, e.g.
 * "መከ5678": "ሌላ" says how to read the input and is no part of the plate.
 *
 * `normalized` is the identity of a plate (unique in `vehicles.plate_normalized`);
 * `raw` keeps exactly what was typed for audit purposes.
 */
final readonly class PlateNumber implements Stringable
{
    /**
     * Characters treated as a separator between the three parts: every Unicode
     * dash, whitespace and the underscore (as people type them).
     */
    private const string SEPARATORS = '/[\p{Pd}\x{2212}\s_]+/u';

    /**
     * The separator between region and code is optional (letters → digits is
     * unambiguous); the one between code and number is required.
     */
    private const string FORMAT = '/^(?<region>\p{L}{2,4})-?(?<code>\d{1,2})-(?<number>[A-Z]?\d{4,6})$/u';

    /** Letters and digits in an identifier that is not a regional plate. */
    private const int OTHER_MIN = 3;

    private const int OTHER_MAX = 20;

    private function __construct(
        public string $raw,
        public string $normalized,
        public PlateRegion $region,
        public string $code,
        public string $number,
    ) {}

    /**
     * @throws InvalidPlateNumber
     */
    public static function parse(string $raw): self
    {
        $value = class_exists(Normalizer::class)
            ? (Normalizer::normalize($raw, Normalizer::FORM_KC) ?: $raw)
            : $raw;

        $value = (string) preg_replace(self::SEPARATORS, '-', $value);
        $value = mb_strtoupper(trim($value, '-'));

        $other = PlateRegion::Other;

        if (preg_match("/^(?:{$other->value}|{$other->latinCode()})-(?<rest>.+)$/u", $value, $parts) === 1) {
            return self::other($raw, $parts['rest']);
        }

        if (preg_match(self::FORMAT, $value, $parts) !== 1) {
            throw InvalidPlateNumber::malformed($raw);
        }

        $region = PlateRegion::fromPrefix($parts['region']);

        if ($region === null) {
            throw InvalidPlateNumber::unknownRegion($raw, $parts['region']);
        }

        $code = str_pad($parts['code'], 2, '0', STR_PAD_LEFT);

        return new self(
            raw: $raw,
            normalized: "{$region->value}-{$code}-{$parts['number']}",
            region: $region,
            code: $code,
            number: $parts['number'],
        );
    }

    /**
     * A vehicle whose identifier is not a region-code-number plate — special
     * equipment, defence, police, diplomatic, temporary or foreign plates, or
     * a chassis number where there is no plate. Only its letters and digits
     * are its identity, so "መከ 5678" and "መከ-5678" are one vehicle, kept as
     * "መከ5678" with `region` Other. It has no dash, so it can never be taken
     * for a regional plate.
     *
     * @throws InvalidPlateNumber
     */
    private static function other(string $raw, string $identifier): self
    {
        $identifier = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $identifier);
        $length = mb_strlen($identifier);

        if ($length < self::OTHER_MIN || $length > self::OTHER_MAX) {
            throw InvalidPlateNumber::malformed($raw);
        }

        $region = PlateRegion::Other;

        return new self(
            raw: $raw,
            normalized: $identifier,
            region: $region,
            code: '',
            number: $identifier,
        );
    }

    /**
     * Bring a partial plate typed into a search box into the stored spelling
     * (separators and letter case), without requiring it to be a whole plate.
     */
    public static function searchTerm(string $term): string
    {
        $value = class_exists(Normalizer::class)
            ? (Normalizer::normalize($term, Normalizer::FORM_KC) ?: $term)
            : $term;

        return mb_strtoupper(trim((string) preg_replace(self::SEPARATORS, '-', $value), '-'));
    }

    public static function tryParse(string $raw): ?self
    {
        try {
            return self::parse($raw);
        } catch (InvalidPlateNumber) {
            return null;
        }
    }

    public function equals(self $other): bool
    {
        return $this->normalized === $other->normalized;
    }

    public function __toString(): string
    {
        return $this->normalized;
    }
}
