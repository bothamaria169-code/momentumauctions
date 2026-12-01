<?php
/**
 * "Show amounts in my currency" for SADC buyers. Invoices and payments stay in rand (EFT into the
 * official account); this only shows an approximate conversion next to the rand figures.
 *
 * Rates: rand per unit is fetched once a day from open.er-api.com (free, no key) and kept in the
 * setting fx_rates. If the server cannot reach it, the last saved rates are used; with none at all,
 * the currency selector simply does not show. Admin → Fees & terms can switch it off (fx_on = 0).
 */

/** The currencies SADC buyers use, as code => label. NAD, LSL and SZL are pegged 1:1 to the rand. */
const FX_CURRENCIES = [
    'USD' => 'US dollar (USD)', 'BWP' => 'Botswana pula (BWP)', 'NAD' => 'Namibian dollar (NAD)', 'ZMW' => 'Zambian kwacha (ZMW)',
    'MZN' => 'Mozambican metical (MZN)', 'MWK' => 'Malawian kwacha (MWK)', 'ZWG' => 'Zimbabwe gold (ZiG)', 'SZL' => 'Eswatini lilangeni (SZL)',
    'LSL' => 'Lesotho loti (LSL)', 'AOA' => 'Angolan kwanza (AOA)', 'TZS' => 'Tanzanian shilling (TZS)', 'CDF' => 'Congolese franc (CDF)',
    'MGA' => 'Malagasy ariary (MGA)', 'MUR' => 'Mauritian rupee (MUR)', 'SCR' => 'Seychelles rupee (SCR)', 'KMF' => 'Comorian franc (KMF)',
    'EUR' => 'Euro (EUR)', 'GBP' => 'British pound (GBP)',
];

/** The usual currency for each SADC country, to pre-select it. Zimbabwe and the DRC trade mostly in US dollars. */
const FX_COUNTRY_CURRENCY = ['ZW' => 'USD', 'BW' => 'BWP', 'NA' => 'NAD', 'ZM' => 'ZMW', 'MZ' => 'MZN', 'MW' => 'MWK', 'SZ' => 'SZL',
    'LS' => 'LSL', 'AO' => 'AOA', 'TZ' => 'TZS', 'CD' => 'USD', 'MG' => 'MGA', 'MU' => 'MUR', 'SC' => 'SCR', 'KM' => 'KMF'];

function fx_on(): bool
{
    return setting('fx_on', '1') === '1';
}

/** @return array{at: int, rates: array<string, float>} rates = units of that currency per R1 */
function fx_rates(): array
{
    $saved = json_decode(setting('fx_rates', ''), true);
    $saved = is_array($saved) ? $saved + ['at' => 0, 'rates' => [], 'tried' => 0] : ['at' => 0, 'rates' => [], 'tried' => 0];
    // Once a day; after a failed try, wait an hour before trying again so no page is slowed down.
    if ($saved['at'] < time() - 86400 && (int) $saved['tried'] < time() - 3600 && function_exists('curl_init')) {
        $saved['tried'] = time();
        $handle = curl_init('https://open.er-api.com/v6/latest/ZAR');
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 3]);
        $body = json_decode((string) curl_exec($handle), true);
        curl_close($handle);
        if (($body['result'] ?? '') === 'success' && is_array($body['rates'] ?? null)) {
            $rates = [];
            foreach (array_keys(FX_CURRENCIES) as $code) {
                if ((float) ($body['rates'][$code] ?? 0) > 0) {
                    $rates[$code] = (float) $body['rates'][$code];
                }
            }
            if ($rates) {
                $saved['at'] = time();
                $saved['rates'] = $rates;
            }
        }
        set_setting('fx_rates', json_encode($saved));
    }
    return ['at' => (int) $saved['at'], 'rates' => (array) $saved['rates']];
}

/**
 * The "Show amounts in" selector. Any element on the page with data-zar="12345" gets an
 * approximate conversion after it; scripts can use window.momentumFx(n) and listen for "fxchange".
 */
function fx_selector_html(string $country = ''): string
{
    if (!fx_on()) {
        return '';
    }
    $fx = fx_rates();
    if (!$fx['rates']) {
        return '';
    }
    $options = '<option value="">Rand only (ZAR)</option>';
    foreach (FX_CURRENCIES as $code => $label) {
        if (isset($fx['rates'][$code])) {
            $options .= '<option value="' . e($code) . '">' . e($label) . '</option>';
        }
    }
    $default = FX_COUNTRY_CURRENCY[$country] ?? '';
    return '<div class="fx-box help" data-rates="' . e(json_encode($fx['rates'])) . '" data-default="' . e($default) . '">'
        . '<label><i class="fa-solid fa-coins"></i> Outside South Africa? Show amounts in <select class="select fx-select" style="width:auto;display:inline-block;padding:.25rem 2rem .25rem .5rem">' . $options . '</select></label>'
        . '<br><small>Approximate, at the exchange rate of ' . e(date('j M Y', $fx['at'])) . '. You always pay the rand amount on your invoice by EFT; your bank converts it at its own rate.</small></div>'
        . '<script>(function(){var box=document.currentScript.previousElementSibling,sel=box.querySelector(".fx-select"),rates=JSON.parse(box.dataset.rates);'
        . 'var saved="";try{saved=localStorage.getItem("momentumFx")||"";}catch(e){}sel.value=saved||box.dataset.default||"";'
        . 'window.momentumFx=function(n){var c=sel.value,r=rates[c];if(!c||!r||!n)return"";var v=n*r;'
        . 'return"≈ "+c+" "+(v>=100?Math.round(v).toLocaleString("en-US"):v.toFixed(2));};'
        . 'function paint(){document.querySelectorAll("[data-zar]").forEach(function(el){var s=el.nextElementSibling;'
        . 'if(!s||!s.classList.contains("fx-out")){s=document.createElement("small");s.className="fx-out";s.style.cssText="display:block;font-weight:400;opacity:.75";el.after(s);}'
        . 's.textContent=window.momentumFx(+el.dataset.zar);});document.dispatchEvent(new Event("fxchange"));}'
        . 'sel.addEventListener("change",function(){try{localStorage.setItem("momentumFx",sel.value);}catch(e){}paint();});'
        . 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",paint);}else{paint();}})();</script>';
}
