<?php
// Daily forecast for the REST API (api/v1/): turns the hourly multi-model forecast (api/forecast_lib.php) and, when it is
// available, the ensemble (api/ensemble_lib.php) into one entry per day, plus a Greek text for text-to-speech.
//
// The rules follow the Methodology section of README.md, reduced to whole days and without the per-user settings of the app
// (every model counts the same — no reliability weights, no bias correction):
//   - a model's day: min / max temperature, rain total, strongest mean wind, strongest gust, speed-weighted mean wind direction,
//     and a condition (thunderstorm, snow, rain, light rain, fog, clear, partly cloudy, overcast — see day_condition());
//   - a model whose hours that day are a copy of an earlier model (the "seamless" regional models outside their domain) is left out;
//   - chance of rain = share of models with >= 1 mm that day, blended 0.7 / 0.3 with the ensemble probability of >= 1 mm (ENS_BETA);
//   - agreement: the share of models that show the winning condition (>= 80 % high, >= 50 % medium, else low), lowered to low when the
//     chance of rain is between 35 and 65 % or the models' highs are 8 °C or more apart, and to medium at 20-80 % or 4 °C.
declare(strict_types=1);

const API_DAY_RAIN_MM = 1.0;    // a "wet" day for one model (as the 24 h threshold of the app)
const API_ENS_BETA = 0.7;       // weight of the ensemble probability (ENS_BETA in js/app.js)
const API_WIND_THR = 30.0;      // km/h, strong mean wind
const API_GUST_THR = 60.0;      // km/h, strong gusts
const API_DIRS = [['N', 'βόρειος'], ['NE', 'βορειοανατολικός'], ['E', 'ανατολικός'], ['SE', 'νοτιοανατολικός'], ['S', 'νότιος'], ['SW', 'νοτιοδυτικός'], ['W', 'δυτικός'], ['NW', 'βορειοδυτικός']];
const API_COND_EL = ['thunderstorm' => 'καταιγίδες', 'snow' => 'χιόνι', 'rain' => 'βροχή', 'light_rain' => 'ασθενής βροχή', 'fog' => 'ομίχλη',
    'clear' => 'αίθριος καιρός', 'partly_cloudy' => 'λίγα σύννεφα', 'overcast' => 'συννεφιά'];
const API_WEEKDAYS_EL = ['Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο'];

function api_mean(array $v): ?float { $v = array_values(array_filter($v, fn($x) => $x !== null)); return $v ? array_sum($v) / count($v) : null; }
function api_round(?float $v, int $d = 1): ?float { return $v === null ? null : round($v, $d); }

/* the condition of one model on one day (a key of API_COND_EL) from its hourly values */
function day_condition(array $code, array $prec, array $cloud, array $hours): string
{
    $codes = array_values(array_filter($code, fn($x) => $x !== null));
    $rain = array_sum(array_filter($prec, fn($x) => $x !== null));
    foreach ($codes as $c) if ($c >= 95) return 'thunderstorm';
    $snow = count(array_filter($codes, fn($c) => ($c >= 71 && $c <= 77) || $c === 85 || $c === 86));
    if ($snow && $rain >= API_DAY_RAIN_MM) return 'snow';
    if ($rain >= API_DAY_RAIN_MM) return 'rain';
    if ($rain >= 0.2) return 'light_rain';
    if (count(array_filter($codes, fn($c) => $c === 45 || $c === 48)) >= 3) return 'fog';
    // cloud over the daytime hours (08-19 local); without cloud data, from the weather codes
    $day = [];
    foreach ($hours as $k => $h) if ($h >= 8 && $h <= 19 && ($cloud[$k] ?? null) !== null) $day[] = $cloud[$k];
    $cc = api_mean($day);
    if ($cc === null) {
        $m = $codes ? max($codes) : 0;
        return $m >= 3 ? 'overcast' : ($m >= 2 ? 'partly_cloudy' : 'clear');
    }
    return $cc < 20 ? 'clear' : ($cc < 60 ? 'partly_cloudy' : 'overcast');
}

/* speed-weighted circular mean of directions (degrees) */
function circ_mean(array $dirs, array $w): ?float
{
    $x = $y = 0.0;
    foreach ($dirs as $i => $d) {
        if ($d === null) continue;
        $wt = max(0.1, (float)($w[$i] ?? 1));
        $x += $wt * cos(deg2rad((float)$d)); $y += $wt * sin(deg2rad((float)$d));
    }
    if (abs($x) < 1e-9 && abs($y) < 1e-9) return null;
    return fmod(rad2deg(atan2($y, $x)) + 360.0, 360.0);
}

function dir_name(?float $deg): ?array
{
    if ($deg === null) return null;
    return API_DIRS[(int)round($deg / 45) % 8];
}

/* identical hours of two models (copies of "seamless" models outside their domain) */
function same_series(array $a, array $b): bool
{
    foreach (['temperature_2m', 'precipitation', 'wind_speed_10m'] as $v) {
        $x = $a[$v] ?? []; $y = $b[$v] ?? [];
        if (count($x) !== count($y)) return false;
        foreach ($x as $i => $val) {
            if (($val === null) !== ($y[$i] === null)) return false;
            if ($val !== null && abs($val - $y[$i]) > 1e-6) return false;
        }
    }
    return true;
}

/**
 * Builds the daily forecast. $fc = decoded api/forecast.php JSON, $ens = decoded ensemble JSON or null.
 * Returns a list of days (see README "REST API" for the fields).
 */
function api_daily(array $fc, ?array $ens, int $days, int $start = 0): array
{
    $time = $fc['time'];
    $dates = [];
    foreach ($time as $i => $t) $dates[substr($t, 0, 10)][] = $i;
    try { $tz = new DateTimeZone((string)($fc['timezone'] ?? 'Europe/Athens')); } catch (Throwable $e) { $tz = new DateTimeZone('Europe/Athens'); }
    $today = new DateTimeImmutable('today', $tz);
    $out = [];
    $dayNo = 0;
    foreach ($dates as $date => $idx) {
        if ($dayNo >= $days) break;
        $offset = (int)$today->diff(new DateTimeImmutable($date, $tz))->format('%r%a');   // 0 = today, 1 = tomorrow (local time of the place)
        if ($offset < $start) continue;
        if (count($idx) < 12) continue;                         // a fragment of a day at the end of the forecast
        $hours = array_map(fn($i) => (int)substr($time[$i], 11, 2), $idx);
        $models = [];
        $kept = [];                                             // the day's hourly slices of the models already counted
        foreach ($fc['providers'] as $p) {
            $h = $p['hourly'];
            $slice = [];
            foreach (['temperature_2m', 'precipitation', 'wind_speed_10m', 'wind_gusts_10m', 'wind_direction_10m', 'cloud_cover', 'weather_code'] as $v) {
                $slice[$v] = array_map(fn($i) => isset($h[$v][$i]) ? (float)$h[$v][$i] : null, $idx);
            }
            $temps = array_values(array_filter($slice['temperature_2m'], fn($x) => $x !== null));
            if (count($temps) < 12) continue;                   // no real data that day
            $copy = false;
            foreach ($kept as $k) if (same_series($k, $slice)) { $copy = true; break; }
            if ($copy) continue;
            $kept[] = $slice;
            $prec = array_filter($slice['precipitation'], fn($x) => $x !== null);
            $wind = array_filter($slice['wind_speed_10m'], fn($x) => $x !== null);
            $gust = array_filter($slice['wind_gusts_10m'], fn($x) => $x !== null);
            $models[] = [
                'id' => $p['id'], 'name' => $p['name'], 'family' => $p['family'] ?? null,
                'temp_min' => round(min($temps), 1), 'temp_max' => round(max($temps), 1),
                'precip_mm' => $prec ? round(array_sum($prec), 1) : null,
                'wind_kmh' => $wind ? round(max($wind), 1) : null,
                'gust_kmh' => $gust ? round(max($gust), 1) : null,
                'wind_dir_deg' => ($d = circ_mean($slice['wind_direction_10m'], $slice['wind_speed_10m'])) === null ? null : (int)round($d),
                'conditions' => day_condition(array_map(fn($x) => $x === null ? null : (int)$x, $slice['weather_code']), $slice['precipitation'], $slice['cloud_cover'], $hours),
            ];
        }
        if (!$models) continue;
        $col = fn(string $k) => array_values(array_filter(array_column($models, $k), fn($x) => $x !== null));
        $tmin = $col('temp_min'); $tmax = $col('temp_max'); $pr = $col('precip_mm'); $wd = $col('wind_kmh'); $gs = $col('gust_kmh');
        // votes
        $n = count($models);
        $vote = fn(array $vals, float $thr) => $vals ? count(array_filter($vals, fn($x) => $x >= $thr)) / count($vals) : null;
        $pRainVote = $vote($pr, API_DAY_RAIN_MM);
        $pWindVote = $vote($wd, API_WIND_THR);
        $pGustVote = $vote($gs, API_GUST_THR);
        // the ensemble's 24 h block that starts at this date's 00:00
        $ensRain = $ensWind = $ensGust = null;
        if ($ens && !empty($ens['time'])) {
            $first = array_search($date . 'T00:00', $ens['time'], true);
            if ($first !== false && $first % 24 === 0) {
                $b = intdiv((int)$first, 24);
                $ensRain = $ens['p_rain'][24][$b] ?? $ens['p_rain']['24'][$b] ?? null;
                $ensWind = $ens['p_wind'][24][$b] ?? $ens['p_wind']['24'][$b] ?? null;
                $ensGust = $ens['p_gust'][24][$b] ?? $ens['p_gust']['24'][$b] ?? null;
            }
        }
        $blend = fn(?float $v, ?float $e) => $v === null ? $e : ($e === null ? $v : API_ENS_BETA * $e + (1 - API_ENS_BETA) * $v);
        $pRain = $blend($pRainVote, $ensRain === null ? null : (float)$ensRain);
        // winning condition
        $cnt = array_count_values(array_column($models, 'conditions'));
        $order = array_keys(API_COND_EL);   // ties: the more severe wins
        $best = null; $bestN = -1;
        foreach ($order as $c) if (($cnt[$c] ?? 0) > $bestN) { $best = $c; $bestN = $cnt[$c] ?? 0; }
        $share = $bestN / $n;
        // agreement
        $spread = $tmax ? max($tmax) - min($tmax) : 0.0;
        $sd = 0.0;
        if (count($tmax) > 1) { $m = array_sum($tmax) / count($tmax); $sd = sqrt(array_sum(array_map(fn($x) => ($x - $m) ** 2, $tmax)) / count($tmax)); }
        $level = $share >= 0.8 ? 'high' : ($share >= 0.5 ? 'medium' : 'low');
        $rank = ['low' => 0, 'medium' => 1, 'high' => 2];
        $cap = 'high';
        if ($pRain !== null && $pRain >= 0.35 && $pRain <= 0.65) $cap = 'low';
        elseif ($pRain !== null && $pRain >= 0.2 && $pRain <= 0.8) $cap = 'medium';
        if ($spread >= 8) $cap = 'low';
        elseif ($spread >= 4 && $rank[$cap] > 1) $cap = 'medium';
        if ($rank[$cap] < $rank[$level]) $level = $cap;
        $dirDeg = circ_mean(array_column($models, 'wind_dir_deg'), array_column($models, 'wind_kmh'));
        $dn = dir_name($dirDeg);
        $ts = strtotime($date . ' 12:00:00 UTC');
        $out[] = [
            'date' => $date,
            'weekday' => API_WEEKDAYS_EL[(int)gmdate('w', $ts)],
            'day_offset' => $offset,
            'temperature' => [
                'min_c' => api_round(api_mean($tmin)), 'max_c' => api_round(api_mean($tmax)),
                'min_range_c' => $tmin ? [min($tmin), max($tmin)] : null, 'max_range_c' => $tmax ? [min($tmax), max($tmax)] : null,
            ],
            'precipitation' => [
                'probability_pct' => $pRain === null ? null : (int)round($pRain * 100),
                'probability_models_pct' => $pRainVote === null ? null : (int)round($pRainVote * 100),
                'probability_ensemble_pct' => $ensRain === null ? null : (int)round($ensRain * 100),
                'amount_mm' => api_round(api_mean($pr)),
                'amount_range_mm' => $pr ? [min($pr), max($pr)] : null,
            ],
            'wind' => [
                'speed_kmh' => api_round(api_mean($wd), 0),
                'gust_kmh' => api_round(api_mean($gs), 0),
                'direction_deg' => $dirDeg === null ? null : (int)round($dirDeg),
                'direction' => $dn[0] ?? null, 'direction_el' => $dn[1] ?? null,
                'strong_wind_probability_pct' => ($p = $blend($pWindVote, $ensWind === null ? null : (float)$ensWind)) === null ? null : (int)round($p * 100),
                'strong_gust_probability_pct' => ($p = $blend($pGustVote, $ensGust === null ? null : (float)$ensGust)) === null ? null : (int)round($p * 100),
            ],
            'conditions' => ['code' => $best, 'label' => API_COND_EL[$best], 'models_pct' => (int)round($share * 100)],
            'agreement' => [
                'level' => $level,
                'condition_share_pct' => (int)round($share * 100),
                'temp_max_spread_c' => round($spread, 1),
                'temp_max_stddev_c' => round($sd, 1),
                'models' => $n,
            ],
            'models' => $models,
        ];
        $dayNo++;
    }
    return $out;
}

/* ---------------- Greek text for text-to-speech ---------------- */

function tts_num(float $v): string { $r = (int)round($v); return $r < 0 ? 'μείον ' . abs($r) : (string)$r; }
function tts_round(float $v, int $step): int { return (int)(round($v / $step) * $step); }

/* "σήμερα" / "αύριο" / weekday, from the day's distance to today ($i, its place in the list, only when that is missing) */
function tts_day(array $d, int $i): string
{
    $o = $d['day_offset'] ?? $i;
    return $o === 0 ? 'σήμερα' : ($o === 1 ? 'αύριο' : $d['weekday']);
}

function tts_rain(array $d, bool $short): string
{
    $p = $d['precipitation']['probability_pct'];
    if ($p === null) return '';
    $pr = tts_round((float)$p, 10);
    if ($pr < 20) return $short ? '' : 'Δεν αναμένεται βροχή.';
    if ($pr < 40) return $short ? "μικρή πιθανότητα βροχής $pr τοις εκατό" : "Μικρή πιθανότητα βροχής, $pr τοις εκατό.";
    if ($short) return "πιθανότητα βροχής $pr τοις εκατό";
    $mm = $d['precipitation']['amount_mm'];
    $amount = $mm === null ? '' : ($mm < 1 ? ', λιγότερο από ένα χιλιοστό' : ($mm < 1.5 ? ', περίπου ένα χιλιοστό' : ', περίπου ' . (int)round($mm) . ' χιλιοστά'));
    return "Πιθανότητα βροχής $pr τοις εκατό$amount.";
}

function tts_wind(array $d, bool $gusts): string
{
    $w = $d['wind']['speed_kmh'];
    if ($w === null) return '';
    if ($w < 10) return 'Ασθενής άνεμος.';
    $dir = $d['wind']['direction_el'] ? ' ' . $d['wind']['direction_el'] : '';
    $s = "Άνεμος$dir έως " . tts_round((float)$w, 5) . ' χιλιόμετρα την ώρα';
    $g = $d['wind']['gust_kmh'];
    if ($gusts && $g !== null && $g >= $w + 15) $s .= ', με ριπές έως ' . tts_round((float)$g, 5);
    return $s . '.';
}

function tts_agree(array $d): string
{
    return ['high' => 'Τα μοντέλα συμφωνούν.', 'medium' => 'Τα μοντέλα συμφωνούν εν μέρει.', 'low' => 'Τα μοντέλα διαφωνούν, η πρόγνωση είναι αβέβαιη.'][$d['agreement']['level']];
}

function tts_temps(array $d, bool $units): string
{
    $t = $d['temperature'];
    return 'από ' . tts_num((float)$t['min_c']) . ' έως ' . tts_num((float)$t['max_c']) . ($units ? ' βαθμούς Κελσίου' : ' βαθμούς');
}

function ucfirst_el(string $s): string { return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1); }

/* One day in full: conditions, temperature, rain, wind, agreement */
function tts_day_full(array $d, int $i, ?string $place, bool $gusts = true): string
{
    $head = ($place !== null && $place !== '' ? $place . ', ' . tts_day($d, $i) : ucfirst_el(tts_day($d, $i)));
    $parts = [$head . ', ' . $d['conditions']['label'] . ', θερμοκρασία ' . tts_temps($d, true) . '.', tts_rain($d, false), tts_wind($d, $gusts), tts_agree($d)];
    return implode(' ', array_filter($parts));
}

/* One day in short (multi-day summaries) */
function tts_day_short(array $d, int $i, int $level): string
{
    $temps = tts_temps($d, false);
    if ($level === 0) $temps = substr($temps, 0, -strlen(' βαθμούς'));      // shortest: "από 2 έως 6" (the unit was said for the first day)
    $s = ucfirst_el(tts_day($d, $i)) . ', ' . $d['conditions']['label'] . ', ' . $temps;
    if ($level >= 2 && ($r = tts_rain($d, true)) !== '') $s .= ', ' . $r;
    if ($d['agreement']['level'] === 'low') $s .= ', αβέβαιη πρόγνωση';
    return $s . '.';
}

/**
 * The spoken summary (about 400 characters at most): the first day in full, then one short sentence per further day. The most
 * detailed version that fits is used; with many days the details are dropped step by step.
 */
function tts_summary(array $daily, ?string $place, int $max = 400): string
{
    if (!$daily) return 'Δεν υπάρχουν διαθέσιμα δεδομένα πρόγνωσης.';
    if (count($daily) === 1) {
        $s = tts_day_full($daily[0], 0, $place);
        return mb_strlen($s) <= $max ? $s : tts_day_full($daily[0], 0, $place, false);
    }
    $variants = [];
    foreach ([[true, 2], [false, 2], [false, 1]] as [$gusts, $level]) {
        $rest = [];
        foreach (array_slice($daily, 1) as $k => $d) $rest[] = tts_day_short($d, $k + 1, $level);
        $variants[] = tts_day_full($daily[0], 0, $place, $gusts) . ' ' . implode(' ', $rest);
    }
    // shorter: the first day compact (rain chance, wind only when strong, agreement), then the short days
    $d0 = $daily[0];
    $head = ($place ? $place . ', ' . tts_day($d0, 0) : ucfirst_el(tts_day($d0, 0))) . ', ' . $d0['conditions']['label'] . ', ' . tts_temps($d0, true);
    $r0 = tts_rain($d0, true);
    $w0 = $d0['wind']['speed_kmh'];
    $wind0 = ($w0 !== null && $w0 >= API_WIND_THR) ? 'ισχυρός άνεμος έως ' . tts_round((float)$w0, 5) . ' χιλιόμετρα την ώρα' : '';
    $rest = [];
    foreach (array_slice($daily, 1) as $k => $d) $rest[] = tts_day_short($d, $k + 1, 1);
    foreach ([true, false] as $withWind) {
        $first = $head . ($r0 !== '' ? ', ' . $r0 : '') . ($withWind && $wind0 !== '' ? ', ' . $wind0 : '') . '. ' . tts_agree($d0);
        $variants[] = $first . ' ' . implode(' ', $rest);
    }
    $rest0 = [];
    foreach (array_slice($daily, 1) as $k => $d) $rest0[] = tts_day_short($d, $k + 1, 0);
    $variants[] = $first . ' ' . implode(' ', $rest0);
    foreach ($variants as $v) if (mb_strlen($v) <= $max) return $v;
    // still too long (7 days with long names): cut at the last full sentence that fits
    $v = end($variants);
    $cut = mb_substr($v, 0, $max);
    $p = mb_strrpos($cut, '.');
    return $p !== false ? mb_substr($cut, 0, $p + 1) : $cut;
}
