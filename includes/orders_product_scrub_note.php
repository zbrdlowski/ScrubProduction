<?php
declare(strict_types=1);

const ORDER_ITEM_SCRUB_NOTE_OVERRIDE = '_scrub_note_override';
const ORDER_PRODUCT_SCRUB_NOTE = '_product_scrub_note';

function ordersItemScrubNoteOverride(array $options): ?string
{
    $value = $options[ORDER_ITEM_SCRUB_NOTE_OVERRIDE] ?? null;
    return is_string($value) ? $value : null;
}

function ordersProductScrubNoteOverride(array $sourceMeta): ?string
{
    $value = $sourceMeta[ORDER_PRODUCT_SCRUB_NOTE] ?? null;
    return is_string($value) ? $value : null;
}

/** Use the current row's Scrub Note when replacing source_meta. Bind the new JSON to both placeholders. */
function ordersSourceMetaPreservingProductScrubNoteSql(): string
{
    $path = '$.' . ORDER_PRODUCT_SCRUB_NOTE;
    return "CASE
        WHEN JSON_TYPE(JSON_EXTRACT(IF(JSON_VALID(source_meta), source_meta, '{}'), '$path')) = 'STRING'
        THEN JSON_SET(?, '$path', JSON_UNQUOTE(JSON_EXTRACT(source_meta, '$path')))
        ELSE ?
    END";
}
