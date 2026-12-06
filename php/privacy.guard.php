<?php
function applyDataMasking($pdo, $text) {
    $stmt = $pdo->query("SELECT real_text, masked_token FROM ai_masking_rules WHERE is_active = TRUE ORDER BY LENGTH(real_text) DESC");
    $rules = $stmt->fetchAll();

    $maskedText = $text;
    $appliedMap = [];

    foreach ($rules as $rule) {
        if (stripos($maskedText, $rule['real_text']) !== false) {
            $maskedText = str_ireplace($rule['real_text'], $rule['masked_token'], $maskedText);
            $appliedMap[$rule['masked_token']] = $rule['real_text'];
        }
    }

    return [
        'masked_text' => $maskedText,
        'map' => $appliedMap,
        'is_masked' => !empty($appliedMap)
    ];
}

function restoreDataMasking($dataOrText, $appliedMap) {
    if (empty($appliedMap)) return $dataOrText;

    if (is_string($dataOrText)) {
        foreach ($appliedMap as $token => $realText) {
            $dataOrText = str_replace($token, $realText, $dataOrText);
        }
        return $dataOrText;
    }

    if (is_array($dataOrText)) {
        foreach ($dataOrText as $key => $val) {
            $dataOrText[$key] = restoreDataMasking($val, $appliedMap);
        }
    }

    return $dataOrText;
}
