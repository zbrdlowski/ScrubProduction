<?php
declare(strict_types=1);

/**
 * DEPARTMENT & SUBCATEGORY CLASSIFICATION CONFIG
 * ================================================
 * Tento súbor je jediné miesto kde sa definuje mapovanie custom_label prefixov
 * na departmenty a podkategórie. Upravuj tu — nikde inde.
 *
 * PRAVIDLÁ:
 *  - Prefix = všetko pred prvým podtržítkom (underscore) v custom_label / SKU
 *  - Jeden prefix môže patriť viacerým departmentom (napr. GFP_ → G + P + F)
 *  - Subcategory je podkategória v rámci departmentu Graphics
 *  - Upsellové položky (auto-generated) sa riadia vlastnou logikou nižšie
 *
 * DEPARTMENTS:
 *   G = Graphics
 *   P = Plastics
 *   S = Seat Cover
 *   F = Fitting
 */

// ---------------------------------------------------------------------------
// 1.  PREFIX → DEPARTMENT(Y) MAPPING
//     Kľúč = prefix (uppercase, bez podtržítka)
//     Hodnota = pole department kódov
// ---------------------------------------------------------------------------
const DEPT_PREFIX_MAP = [
  // --- Pure Graphics ---
  'G'     => ['G'],
  'TF'    => ['G','F'],          // TF bez P (len grafika, nie plasty)

  // --- Graphics produced with warehouse preparation ---
  'G_MC'  => ['G', 'P'],         // Moto Carpet / Bike Mat is prepared in the plastics warehouse

  // --- Pure Plastics ---
  'P'     => ['P'],
  'PS'    => ['P', 'S'],     // Plastics + Seat Cover
  'PF'    => ['P', 'F'],     // Plastics + Fitting

  // --- Pure Seat Cover ---
  'S'     => ['S'],
  'GS'    => ['G', 'S'],     // Graphics + Seat Cover

  // --- Graphics + Fitting (bez plastov) ---
  // (tu žiaden príklad zatiaľ — miesto pre budúce prefixe)

  // --- Graphics + Plastics + Fitting (kompletné sety) ---
  'GFP'   => ['G', 'P', 'F'],
  'GFPS'  => ['G', 'P', 'F', 'S'],

  // --- Transfer Foil sets (Graphics + Plastics) ---
  'TFP'   => ['G', 'P','F'],
  'TFPS'  => ['G', 'P', 'S','F'],

  // ---------------------------------------------------------------------------
  // DOPLŇ SEM nové prefixe v prípade zmeny sortimentu.
  // Formát:  'PREFIX' => ['X', 'Y', ...],
  // ---------------------------------------------------------------------------
];

// ---------------------------------------------------------------------------
// 2.  GRAPHICS SUBCATEGORIES
//     Položky, ktorých item_type_code je 'G', môžu mať podkategóriu.
//     Kľúč = prefix custom_label (uppercase, bez podtržítka)
//     Hodnota = subcategory kód (interný, pre zobrazenie v UI)
//
//     Poznámka: tieto prefixe musia byť PODMNOŽINOU prefixov mapovaných
//     na ['G', ...] vyššie. Definuješ tu len podkategóriu, nie department.
// ---------------------------------------------------------------------------
const GRAPHICS_SUBCAT_PREFIX_MAP = [
  'G_MF'      => 'MID_FORKS',     // Mid Forks
  'G_RT'      => 'RIM_TAPES',     // Rim Tapes
  'G_SPOKE'   => 'SPOKE_COATS',   // Spoke Coats
  'G_MC'      => 'MOTO_CARPET',   // Moto Carpet / Bike Mat (koberec s logami tímu)
  'G_STICKERS'=> 'STICKERS',      // Rôzne nálepky
  'G_STAND'   => 'STAND',         // Stand graphics
  'G_4PCS'    => '4_PCS_FORK_STICKERS',      // Štvorpárové nálepky (štandardné sú jednopárové, takže špeciálny prefix)
  'G_T-SHIRT' => 'T_SHIRT',       // Tričká 
  'G_HAT'     => 'HAT',           // Čapice
  'G_HOODIE'  => 'HOODIE',        // Mikiny
  // ---------------------------------------------------------------------------
  // DOPLŇ SEM nové grafické podkategórie.
  // Formát:  'G_XYZ' => 'SUBCAT_CODE',
  // ---------------------------------------------------------------------------
];

// Selectable graphics jobs that do not need a bike model or kit specifications.
const GRAPHICS_DESCRIPTION_SUBCATEGORIES = [
  'UNIVERSAL' => 'Universal',
  'PARTS_JOB' => 'Parts job',
];

// Ľudsky čitateľné labely pre subcategory kódy (pre UI)
const GRAPHICS_SUBCAT_LABELS = [
  'MID_FORKS'   => 'Mid Forks',
  'RIM_TAPES'   => 'Rim Tapes',
  'SPOKE_COATS' => 'Spoke Coats',
  'MOTO_CARPET' => 'Moto Carpet',
  'STICKERS'    => 'Stickers',
  'STAND'       => 'Stand',
  '4_PCS_FORK_STICKERS' => '4 PCS Fork Stickers',
  'T_SHIRT' => 'T-Shirt',
  'HAT' => 'Hat',
  'HOODIE' => 'Hoodie',
  // "Virtuálna" subcategory — NEMÁ prefix v GRAPHICS_SUBCAT_PREFIX_MAP, lebo
  // Patch položka nevzniká podľa custom_label prefixu, ale je auto-generovaná
  // pri importe (options_json._auto_generated === 'SEAT_PATCH_AUTO_GRAPHICS').
  // Priradenie k tejto subcategory sa preto deje manuálne v get_order_detail.php.
  'SEAT_PATCH'  => 'Seat Patch',
] + GRAPHICS_DESCRIPTION_SUBCATEGORIES;

// ---------------------------------------------------------------------------
// 3.  UPSELL / AUTO-GENERATED ITEMS
//     Tieto položky sa vytvárajú automaticky pri importe alebo manuálnom
//     pridaní produktu na základe jeho typu a konfigurácie.
//     Nemajú vlastné options formuláre v detaile objednávky.
//     Definícia tu slúži len ako dokumentácia — samotná logika je v importeri.
// ---------------------------------------------------------------------------
const UPSELL_AUTO_TAGS = [
  // Auto-tag (v options_json._auto_generated) => popis
  'SHOPTET_AUTO_FITTING'   => 'Applying/Fitting grafiky (z checkboxu)',
  'SHOPTET_AUTO_SEATCOVER' => 'Seat Cover upsell (z checkboxu)',
  'SHOPTET_AUTO_MIDFORKS'  => 'Mid-Forks upsell (z checkboxu)',
  'SHOPTET_AUTO_GRIP'      => 'Grip Stickers upsell (z checkboxu)',
  'GFP_AUTO_PLASTICS'      => 'Auto-plasty z GFP setu',
  'GFP_AUTO_FITTING'       => 'Auto-fitting z GFP setu',
  'MOTO_CARPET_AUTO_PLASTICS' => 'Auto-plasty pre Moto Carpet / Bike Mat',
  'SEAT_PATCH_AUTO_GRAPHICS' => 'Auto-patch grafika zo Seat Cover',
];

// Tieto auto-tagy NEMAJÚ zobraziť options formulár v detaile objednávky
const UPSELL_NO_OPTIONS_FORM_TAGS = [
  // 'SHOPTET_AUTO_MIDFORKS',
  //'SHOPTET_AUTO_SEATCOVER',
  'SHOPTET_AUTO_FITTING',
  'SHOPTET_AUTO_GRIP',
  'MOTO_CARPET_AUTO_PLASTICS',
];

// ---------------------------------------------------------------------------
// 4.  POMOCNÉ FUNKCIE
// ---------------------------------------------------------------------------

/**
 * Extrahuje prefix z custom_label alebo SKU.
 * Vracia uppercase string pred prvým '_', alebo null ak nenájde.
 *
 * Príklady:
 *   "G_ST00009"        → "G"
 *   "GFP_SE1047_LE"    → "GFP"
 *   "G_MF_123"         → "G_MF"   ← špeciálny prípad pre subcategory detekciu
 *   "TFPS_XYZ"         → "TFPS"
 */
function dept_extract_prefix(?string $value): ?string {
  $value = trim((string)$value);
  if ($value === '') return null;
  // Vezmeme len časť pred prvým '|' (eBay má "GFP_SE1086_R3 | EXACT YEAR W")
  $value = explode('|', $value)[0];
  $value = strtoupper(trim($value));
  if (preg_match('/^([A-Z][A-Z0-9]*(?:_[A-Z][A-Z0-9]*)?)_/', $value, $m)) {
    // Pokus o dvojslovný prefix (napr. G_MF) — pre subcategory detekciu
    return $m[1];
  }
  if (preg_match('/^([A-Z][A-Z0-9]*)$/', $value, $m)) {
    return $m[1]; // Celý string je prefix (napr. "GFP" bez ďalšieho)
  }
  return null;
}

/**
 * Vráti zoznam department kódov pre daný custom_label / SKU.
 * Používa DEPT_PREFIX_MAP. Fallback na starú heuristiku ak prefix neznámy.
 *
 * @return string[]  Napr. ['G', 'P', 'F']
 */
function dept_get_departments(?string $customLabel, ?string $sku = null): array {
  $departments = [];

  foreach ([$customLabel, $sku] as $candidate) {
    $fullPrefix = dept_extract_prefix($candidate);
    if ($fullPrefix === null) continue;

    // Najprv skús celý dvojslovný prefix (G_MF → subcategory, ale stále G dept)
    // Rozlož na jednoduchý prefix (pred prvým _)
    $simplePrefix = explode('_', $fullPrefix)[0];

    if (isset(DEPT_PREFIX_MAP[$fullPrefix])) {
      $departments = DEPT_PREFIX_MAP[$fullPrefix];
      break;
    }
    if (isset(DEPT_PREFIX_MAP[$simplePrefix])) {
      $departments = DEPT_PREFIX_MAP[$simplePrefix];
      break;
    }
  }

  // Some product families use a compound prefix without another separator,
  // for example G_MC004. Merge their configured departments after the generic
  // classification so an existing combination such as GFP never loses a dept.
  foreach ([$customLabel, $sku] as $candidate) {
    $value = strtoupper(trim((string)$candidate));
    if ($value === '') continue;
    $value = strtoupper(trim(explode('|', $value)[0]));

    foreach (DEPT_PREFIX_MAP as $configuredPrefix => $configuredDepartments) {
      if (strpos($configuredPrefix, '_') !== false && strpos($value, $configuredPrefix) === 0) {
        $departments = array_values(array_unique(array_merge($departments, $configuredDepartments)));
      }
    }
  }

  return $departments;
}

/**
 * Vráti subcategory kód pre Graphics položky, alebo null.
 * Používa GRAPHICS_SUBCAT_PREFIX_MAP.
 *
 * POZOR: Zámerne NEPOUŽÍVA dept_extract_prefix() — tá funkcia vyžaduje
 * druhé podtržítko hneď za prefixom (napr. "G_MF_123"), čo v realite
 * nesedí s formátmi ako "G_MC-CUSTOM", "G_MC001" alebo "G_SPOKE/GRE".
 * Namiesto toho porovnávame priamo proti kľúčom v GRAPHICS_SUBCAT_PREFIX_MAP
 * (najdlhší kľúč prvý, aby sa predišlo kolíznym prefixom).
 */
function dept_get_graphics_subcat(?string $customLabel, ?string $sku = null): ?string {
  static $sortedKeys = null;
  if ($sortedKeys === null) {
    $sortedKeys = array_keys(GRAPHICS_SUBCAT_PREFIX_MAP);
    usort($sortedKeys, static fn($a, $b) => strlen($b) <=> strlen($a));
  }

  foreach ([$customLabel, $sku] as $candidate) {
    if ($candidate === null) continue;
    $value = trim((string)$candidate);
    if ($value === '') continue;
    // Ebay môže mať "GFP_SE1086_R3 | EXACT YEAR W" — vezmi len časť pred '|'
    $value = strtoupper(trim(explode('|', $value)[0]));

    foreach ($sortedKeys as $prefixKey) {
      if (strpos($value, $prefixKey) === 0) {
        return GRAPHICS_SUBCAT_PREFIX_MAP[$prefixKey];
      }
    }
  }
  return null;
}

/**
 * Manual Graphics Moto Carpet items need a matching Plastics warehouse row.
 * The explicit stored subcategory is authoritative; SKU/custom label remain
 * fallbacks for older/manual callers that do not submit internal options.
 */
function dept_is_moto_carpet_graphics_item(
  ?string $itemTypeCode,
  ?string $sku = null,
  ?string $customLabel = null,
  ?string $internalOptionsJson = null
): bool {
  if (strtoupper(trim((string) $itemTypeCode)) !== 'G') {
    return false;
  }

  $internalOptions = json_decode((string) $internalOptionsJson, true);
  if (is_array($internalOptions) && strtoupper(trim((string) ($internalOptions['_subcat'] ?? ''))) === 'MOTO_CARPET') {
    return true;
  }

  return dept_get_graphics_subcat($customLabel, $sku) === 'MOTO_CARPET';
}

/**
 * Preserve the source item's options and mark its generated Plastics companion.
 */
function dept_moto_carpet_plastics_options_json(?string $optionsJson, int $sourceLineNo): string {
  $options = json_decode((string) $optionsJson, true);
  if (!is_array($options)) {
    $options = [];
  }

  $options['_auto_generated'] = 'MOTO_CARPET_AUTO_PLASTICS';
  $options['_auto_source_line_no'] = $sourceLineNo;

  return (string) json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Vráti či má daná položka zobraziť options formulár v detaile objednávky.
 * Upsellové auto-generované položky formulár NEMAJÚ.
 */
function dept_has_options_form(?string $optionsJson): bool {
  if ($optionsJson === null) return true;
  $decoded = json_decode($optionsJson, true);
  if (!is_array($decoded)) return true;
  $autoTag = $decoded['_auto_generated'] ?? null;
  if ($autoTag === null) return true;
  return !in_array($autoTag, UPSELL_NO_OPTIONS_FORM_TAGS, true);
}

/**
 * Konvertuje zoznam department kódov na category DB kódy.
 * Zrkadlí logiku pôvodnej oi_item_type_to_category_codes() ale cez config.
 *
 * @param  string[] $departments  Napr. ['G', 'P', 'F']
 * @return string[]               Napr. ['GRAPHICS', 'PLASTICS', 'FITTING']
 */
function dept_to_category_codes(array $departments): array {
  $map = [
    'G' => 'GRAPHICS',
    'P' => 'PLASTICS',
    'S' => 'SEATCOVER',
    'F' => 'FITTING',
  ];
  $out = [];
  foreach ($departments as $d) {
    if (isset($map[$d])) $out[] = $map[$d];
  }
  return array_values(array_unique($out));
}
