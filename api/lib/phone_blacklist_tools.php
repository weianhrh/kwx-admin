<?php
// Shared normalization contract with KWX App and the MySQL migration.
// Only normalizes phone numbers, and never identifiers that happen to be numeric.
function kwx_blacklist_normalize_phone($value): ?string
{
    if (!is_string($value)) return null;
    $phone = str_replace([" ", "\t", "\r", "\n", "-", "(", ")", "+"], '', $value);
    if (preg_match('/^(?:86|0086)(1[0-9]{10})$/D', $phone, $match)) {
        $phone = $match[1];
    }
    return preg_match('/^[0-9]{7,15}$/D', $phone) ? $phone : null;
}

// Pass only a fixed, trusted SQL column reference, never client data.
function kwx_blacklist_phone_sql(string $column): string
{
    $expr = "COALESCE($column, '')";
    foreach (["' '", 'CHAR(9)', 'CHAR(13)', 'CHAR(10)', "'-'", "'('", "')'", "'+'"] as $char) {
        $expr = "REPLACE($expr, $char, '')";
    }
    return "(CASE WHEN $expr REGEXP '^(86|0086)1[0-9]{10}$' THEN RIGHT($expr, 11) ELSE $expr END)";
}

function kwx_blacklist_placeholders(int $size): string
{
    return implode(', ', array_fill(0, $size, '?'));
}
