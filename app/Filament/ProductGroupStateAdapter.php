<?php

namespace App\Filament;

use InvalidArgumentException;

/**
 * Converts the product-group presentation state to the flat document-line
 * state consumed by the Sales and Purchasing services.
 */
final class ProductGroupStateAdapter
{
    /**
     * @param  array<int|string, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    public static function groupLines(array $items): array
    {
        $groups = [];
        $indexes = [];

        foreach ($items as $line) {
            if ($line === [] || $line === null) {
                continue;
            }

            if (! is_array($line)) {
                throw new InvalidArgumentException('Every document line must be an array.');
            }

            $productId = self::integerValue($line['product_id'] ?? null);
            if ($productId === null) {
                throw new InvalidArgumentException('Every document line must contain a product_id.');
            }

            $groupKey = $productId.'|'.(string) ($line['receiving_mode'] ?? '');
            if (! array_key_exists($groupKey, $indexes)) {
                $indexes[$groupKey] = count($groups);
                $groups[] = [
                    'key' => 'product-'.$productId.'-'.count($groups),
                    'product_id' => $productId,
                    'brand_id' => $line['brand_id'] ?? null,
                    'receiving_mode' => $line['receiving_mode'] ?? null,
                    'color_ids' => [],
                    'variant_ids' => [],
                    'variants' => [],
                ];
            }

            $groupIndex = $indexes[$groupKey];
            $groups[$groupIndex]['variants'][] = $line;

            $variantId = self::integerValue($line['variant_id'] ?? null);
            if ($variantId !== null && ! in_array($variantId, $groups[$groupIndex]['variant_ids'], true)) {
                $groups[$groupIndex]['variant_ids'][] = $variantId;
            }

            foreach (self::colorIds($line) as $colorId) {
                if (! in_array($colorId, $groups[$groupIndex]['color_ids'], true)) {
                    $groups[$groupIndex]['color_ids'][] = $colorId;
                }
            }
        }

        return $groups;
    }

    /**
     * @param  array<int|string, mixed>  $groups
     * @return array<int, array<string, mixed>>
     */
    public static function flattenGroups(array $groups, bool $deduplicate = false): array
    {
        $items = [];
        $seen = [];

        foreach ($groups as $group) {
            if ($group === [] || $group === null) {
                continue;
            }

            if (! is_array($group)) {
                throw new InvalidArgumentException('Every product group must be an array.');
            }

            $productId = self::integerValue($group['product_id'] ?? null);
            $variants = $group['variants'] ?? [];
            if ($productId === null || ! is_array($variants)) {
                continue;
            }

            if ($variants === [] && (array_key_exists('quantity', $group) || array_key_exists('receiving_mode', $group))) {
                $line = array_filter([
                    'product_id' => $productId,
                    'variant_id' => $group['variant_id'] ?? null,
                    'receiving_mode' => $group['receiving_mode'] ?? null,
                    'quantity' => $group['quantity'] ?? null,
                    'unit_price' => $group['unit_price'] ?? null,
                    'notes' => $group['notes'] ?? null,
                ], static fn (mixed $value): bool => $value !== null);
                $items[] = $line;

                continue;
            }

            if ($variants === [] && (array_key_exists('quantity', $group) || array_key_exists('receiving_mode', $group))) {
                $line = array_filter([
                    'product_id' => $productId,
                    'variant_id' => $group['variant_id'] ?? null,
                    'receiving_mode' => $group['receiving_mode'] ?? null,
                    'quantity' => $group['quantity'] ?? null,
                    'unit_price' => $group['unit_price'] ?? null,
                    'notes' => $group['notes'] ?? null,
                ], static fn (mixed $value): bool => $value !== null);
                $items[] = $line;

                continue;
            }

            foreach ($variants as $variantLine) {
                if ($variantLine === [] || $variantLine === null) {
                    continue;
                }
                if (! is_array($variantLine)) {
                    throw new InvalidArgumentException('Every product-group variant must be an array.');
                }

                $line = $variantLine;
                $line['product_id'] ??= $productId;
                if (array_key_exists('receiving_mode', $group) && $group['receiving_mode'] !== null) {
                    $line['receiving_mode'] ??= $group['receiving_mode'];
                }

                $variantId = self::integerValue($line['variant_id'] ?? null);
                $lineId = self::integerValue($line['id'] ?? null);
                if ($deduplicate && $variantId !== null && $lineId === null) {
                    $duplicateKey = $productId.':'.$variantId;
                    if (isset($seen[$duplicateKey])) {
                        continue;
                    }
                    $seen[$duplicateKey] = true;
                }

                $items[] = $line;
            }
        }

        return $items;
    }

    private static function integerValue(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) || (is_float($value) && floor($value) === $value)
            ? (int) $value
            : null;
    }

    /** @return array<int, int> */
    private static function colorIds(array $line): array
    {
        $ids = [];
        foreach ((array) ($line['color_ids'] ?? []) as $colorId) {
            $value = self::integerValue($colorId);
            if ($value !== null && ! in_array($value, $ids, true)) {
                $ids[] = $value;
            }
        }
        $value = self::integerValue($line['color_id'] ?? null);
        if ($value !== null && ! in_array($value, $ids, true)) {
            $ids[] = $value;
        }

        return $ids;
    }
}
