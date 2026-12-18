<?php
declare(strict_types=1);

/** Remove a repeated parent label, allowing the separator variants used by SEO names. */
function ordersCategoryWithoutPrefix(string $value, string $prefix): string
{
  $words = preg_split('/[\s\p{Pd}\/]+/u', trim($prefix), -1, PREG_SPLIT_NO_EMPTY);
  if (!$words) {
    return $value;
  }

  $pattern = '/^' . implode('[\s\p{Pd}\/]*', array_map(static function (string $word): string {
    return preg_quote($word, '/');
  }, $words)) . '(?=$|[\s\p{Pd}\/])(?:[\s\p{Pd}\/]+)?/iu';

  return trim(preg_replace($pattern, '', $value, 1) ?? $value);
}

/**
 * Compact imported category labels for display only. Never write these values
 * back to options_json: the CSV remains the source for compatibility and edits.
 *
 * @return array{brand: string, model_year: string, code: string}
 */
function ordersCategoryDisplay(string $raw): array
{
  $display = ['brand' => '', 'model_year' => '', 'code' => ''];
  $parts = array_map(static function (string $part): string {
    return trim(preg_replace('/\s+/u', ' ', $part) ?? $part);
  }, explode('|', $raw));

  // Only a hierarchy can carry a separate model code. A single year is not a code.
  $last = $parts[count($parts) - 1];
  if (count($parts) >= 3 && preg_match('/^[A-Z0-9]{2,10}$/i', $last)
    && (count($parts) >= 4 || !preg_match('/^(?:19|20)\d{2}$/', $last))) {
    $display['code'] = strtoupper(array_pop($parts));
  }

  // Free-form labels and unknown suffixes stay readable without guessing their structure.
  $brand = $parts[0] ?? '';
  if (count($parts) > 1) {
    $brand = preg_replace('/\s+Graphics(?:\s+(?:Kit|Decals))?\s*(?:&(?:amp;)?|and)\s*Accessories$/iu', '', $brand) ?? $brand;
  }
  $display['brand'] = $brand;

  $model = isset($parts[1]) ? ordersCategoryWithoutPrefix($parts[1], $brand) : '';
  $details = $model !== '' ? [$model] : [];
  foreach (array_slice($parts, 2) as $part) {
    $part = ordersCategoryWithoutPrefix($part, $brand);
    $part = ordersCategoryWithoutPrefix($part, $model);
    if ($part !== '') {
      $details[] = $part;
    }
  }
  $display['model_year'] = implode(' ', $details);

  return $display;
}
