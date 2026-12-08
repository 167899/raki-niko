<?php
defined('ABSPATH') || exit;

/** Ray casting: чи лежить точка всередині багатокутника [[lat, lng], ...]. */
function raky_point_in_polygon(float $lat, float $lng, array $polygon): bool {
	$inside = false;
	$count  = count($polygon);
	for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
		[$lat_i, $lng_i] = $polygon[$i];
		[$lat_j, $lng_j] = $polygon[$j];
		$crosses = ($lng_i > $lng) !== ($lng_j > $lng);
		if ($crosses && $lat < ($lat_j - $lat_i) * ($lng - $lng_i) / ($lng_j - $lng_i) + $lat_i) {
			$inside = ! $inside;
		}
	}
	return $inside;
}

/** Перша зона за порядком у налаштуваннях, куди потрапляє точка. Зони впорядковані від дешевшої. */
function raky_find_zone(float $lat, float $lng): ?array {
	foreach (raky_get_settings()['zones'] as $zone) {
		if (raky_point_in_polygon($lat, $lng, $zone['polygon'] ?? [])) {
			return $zone;
		}
	}
	return null;
}

function raky_zone_payload(?array $zone): array {
	if (! $zone) {
		return ['in_zone' => false];
	}
	return [
		'in_zone'   => true,
		'zone_id'   => $zone['id'],
		'zone_name' => $zone['name'],
		'outlet_id' => $zone['outlet_id'],
		'fee'       => (float) $zone['fee'],
		'min_order' => (float) $zone['min_order'],
	];
}

function raky_rest_delivery_check(WP_REST_Request $request) {
	$lat = $request->get_param('lat');
	$lng = $request->get_param('lng');
	if (! is_numeric($lat) || ! is_numeric($lng)) {
		return new WP_Error('raky_bad_coords', 'Вкажіть координати.', ['status' => 400]);
	}
	return raky_zone_payload(raky_find_zone((float) $lat, (float) $lng));
}

const RAKY_GEOCODE_URL     = 'https://nominatim.openstreetmap.org/search';
const RAKY_GEOCODE_HIT_TTL = 30 * DAY_IN_SECONDS;
const RAKY_GEOCODE_MISS_TTL = 10 * MINUTE_IN_SECONDS;

/**
 * Вулиця й будинок з адреси клієнта: «вул. Соборна 5, кв. 2» → ["Соборна 5", "5"].
 *
 * @return array{0: string, 1: string}|null
 */
function raky_parse_house(string $address): ?array {
	$clean = preg_replace('/[,\s]*(кв\.?|квартира|під\'?їзд|під\.|офіс|оф\.?|поверх)\s*\S*.*$/iu', '', $address);
	$clean = trim((string) preg_replace('/^(вул\.?|вулиця|просп\.?|проспект|пров\.?|провулок)\s+/iu', '', trim((string) $clean)));
	$clean = trim($clean, " ,.");
	if (! preg_match('/[\s,]+(\d+[а-яєіїa-z]?(?:\/\d+[а-яєіїa-z]?)?)$/iu', $clean, $match)) {
		return null;
	}
	return [(string) preg_replace('/[\s,]+/u', ' ', $clean), mb_strtolower($match[1])];
}

/** Координати будинку або null. Вулиця чи район не підходять: одна вулиця проходить через кілька зон. */
function raky_geocode(string $address): ?array {
	$parsed = raky_parse_house($address);
	if (! $parsed) {
		return null;
	}
	[$query, $house] = $parsed;
	$key    = 'raky_geo_' . md5(mb_strtolower($query));
	$cached = get_transient($key);
	if (is_array($cached)) {
		return $cached['lat'] === null ? null : $cached;
	}

	$bounds = ['lat_min' => 90.0, 'lat_max' => -90.0, 'lng_min' => 180.0, 'lng_max' => -180.0];
	foreach (raky_get_settings()['zones'] as $zone) {
		foreach ($zone['polygon'] as [$lat, $lng]) {
			$bounds = [
				'lat_min' => min($bounds['lat_min'], $lat),
				'lat_max' => max($bounds['lat_max'], $lat),
				'lng_min' => min($bounds['lng_min'], $lng),
				'lng_max' => max($bounds['lng_max'], $lng),
			];
		}
	}
	$url = add_query_arg([
		'q'               => rawurlencode($query),
		'format'          => 'jsonv2',
		'addressdetails'  => 1,
		'limit'           => 5,
		'countrycodes'    => 'ua',
		'accept-language' => 'uk',
		'bounded'         => 1,
		'viewbox'         => implode(',', [$bounds['lng_min'], $bounds['lat_max'], $bounds['lng_max'], $bounds['lat_min']]),
	], RAKY_GEOCODE_URL);
	$response = wp_remote_get($url, ['timeout' => 6, 'user-agent' => 'RakiNiko/1.0']);
	if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
		return null; // Збій сервісу не кешуємо.
	}

	foreach ((array) json_decode(wp_remote_retrieve_body($response), true) as $place) {
		if (mb_strtolower((string) ($place['address']['house_number'] ?? '')) === $house) {
			$found = ['lat' => (float) $place['lat'], 'lng' => (float) $place['lon']];
			set_transient($key, $found, RAKY_GEOCODE_HIT_TTL);
			return $found;
		}
	}
	set_transient($key, ['lat' => null], RAKY_GEOCODE_MISS_TTL);
	return null;
}

/** Зона за текстом адреси. null: вартість доставки вписує менеджер. */
function raky_zone_for_address(string $address): ?array {
	$point = raky_geocode($address);
	return $point ? raky_find_zone($point['lat'], $point['lng']) : null;
}

function raky_rest_delivery_quote(WP_REST_Request $request) {
	$address = sanitize_text_field((string) $request->get_param('address'));
	if ($address === '' || raky_rate_limited('quote', RAKY_QUOTE_RATE_LIMIT)) {
		return ['found' => false];
	}
	$zone = raky_zone_for_address($address);
	return $zone ? ['found' => true, 'fee' => (float) $zone['fee'], 'zone_name' => $zone['name']] : ['found' => false];
}

/*
 * Зони доставки з карти Google My Maps (карта кур'єрської служби).
 * Кожен багатокутник карти стає зоною, ціна береться з назви («Доставка 140 грн»), колір — зі стилю.
 * Синхронізація ручна: кнопка на сторінці «Сайт» або wp raky sync-zones.
 */
const RAKY_ZONES_MAP = 'raky_zones_map'; // ['url' => …, 'synced_at' => timestamp]

/** Ідентифікатор карти з посилання (…/maps/d/edit?mid=XXX…). */
function raky_zones_map_id(string $url): ?string {
	return preg_match('~google\.[a-z.]+/maps/d/.*[?&]mid=([\w-]+)~i', $url, $match) ? $match[1] : null;
}

/**
 * Зони з KML. Порядок — від дешевшої, бо raky_find_zone бере першу зону, куди потрапила точка.
 *
 * @return array|WP_Error
 */
function raky_zones_from_kml(string $kml, array $previous = []) {
	$dom = new DOMDocument();
	if (! @$dom->loadXML($kml, LIBXML_NONET)) {
		return new WP_Error('raky_kml', 'Не вдалося прочитати карту.');
	}
	$xpath = new DOMXPath($dom);
	$xpath->registerNamespace('k', 'http://www.opengis.net/kml/2.2');
	$outlet    = (string) ($previous[0]['outlet_id'] ?? '');
	$min_order = (float) ($previous[0]['min_order'] ?? 0);
	$zones     = [];
	$no_price  = [];
	foreach ($xpath->query('//k:Placemark') as $placemark) {
		$rings = $xpath->query('.//k:Polygon/k:outerBoundaryIs/k:LinearRing/k:coordinates', $placemark);
		if (! $rings->length) {
			continue; // Мітки точок і лінії — не зони.
		}
		$name = trim((string) $xpath->evaluate('string(k:name)', $placemark));
		if (! preg_match('/(\d+(?:[.,]\d+)?)\s*(?:грн|₴|uah)/iu', $name, $price) && ! preg_match('/(\d+(?:[.,]\d+)?)/u', $name, $price)) {
			$no_price[] = $name === '' ? 'без назви' : $name;
			continue;
		}
		$style = (string) $xpath->evaluate('string(k:styleUrl)', $placemark);
		$color = preg_match('/poly-([0-9A-F]{6})/i', $style, $hex) ? '#' . strtoupper($hex[1]) : '#D92B20';
		foreach ($rings as $ring) {
			$polygon = [];
			foreach (preg_split('/\s+/', trim($ring->textContent)) as $point) {
				$parts = explode(',', $point);
				if (count($parts) >= 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
					$polygon[] = [round((float) $parts[1], 6), round((float) $parts[0], 6)];
				}
			}
			if (count($polygon) > 1 && $polygon[0] === end($polygon)) {
				array_pop($polygon); // KML повторює першу точку в кінці.
			}
			if (count($polygon) < 3) {
				continue;
			}
			$zones[] = [
				'id'        => 'z' . (count($zones) + 1),
				'name'      => $name,
				'outlet_id' => $outlet,
				'fee'       => (float) str_replace(',', '.', $price[1]),
				'min_order' => $min_order,
				'color'     => $color,
				'polygon'   => $polygon,
			];
		}
	}
	if ($no_price) {
		return new WP_Error('raky_kml', sprintf('У назві зон немає ціни: %s. Допишіть ціну на карті, наприклад «Доставка 140 грн». Зони не змінено.', implode(', ', array_unique($no_price))));
	}
	if (! $zones) {
		return new WP_Error('raky_kml', 'На карті немає жодної зони (багатокутника). Зони не змінено.');
	}
	usort($zones, static fn (array $a, array $b) => $a['fee'] <=> $b['fee']);
	return $zones;
}

/** Коротко про зони: «35 зон, від 100 до 360 грн». */
function raky_zones_summary(array $zones): string {
	if (! $zones) {
		return 'зон немає';
	}
	$count = count($zones);
	$word  = $count % 10 === 1 && $count % 100 !== 11 ? 'зона' : (in_array($count % 10, [2, 3, 4], true) && ! in_array($count % 100, [12, 13, 14], true) ? 'зони' : 'зон');
	$fees  = array_column($zones, 'fee');
	return sprintf('%d %s, від %s до %s грн', $count, $word, wc_format_localized_decimal(min($fees)), wc_format_localized_decimal(max($fees)));
}

/**
 * Завантажує карту й замінює зони доставки. Повертає текст для адмінки або WP_Error (тоді зони не змінено).
 *
 * @return string|WP_Error
 */
function raky_zones_sync(string $url) {
	$id = raky_zones_map_id($url);
	if (! $id) {
		return new WP_Error('raky_kml', 'Це не схоже на посилання на карту Google My Maps (у ньому має бути mid=…).');
	}
	$response = wp_remote_get('https://www.google.com/maps/d/kml?forcekml=1&mid=' . rawurlencode($id), ['timeout' => 20]);
	if (is_wp_error($response)) {
		return new WP_Error('raky_kml', 'Google Maps не відповідає: ' . $response->get_error_message());
	}
	$body = (string) wp_remote_retrieve_body($response);
	if (wp_remote_retrieve_response_code($response) !== 200 || strpos($body, '<kml') === false) {
		return new WP_Error('raky_kml', 'Карту не вдалося завантажити. Перевірте посилання й те, що карта відкрита для всіх, у кого є посилання.');
	}
	$settings = (array) get_option('raky_settings', []);
	$before   = (array) ($settings['zones'] ?? []);
	$zones    = raky_zones_from_kml($body, $before);
	if (is_wp_error($zones)) {
		return $zones;
	}
	$settings['zones'] = $zones;
	update_option('raky_settings', $settings);
	update_option(RAKY_ZONES_MAP, ['url' => $url, 'synced_at' => time()], false);
	do_action('litespeed_purge_all');
	return sprintf('Зони оновлено з карти. Було: %s. Стало: %s.', raky_zones_summary($before), raky_zones_summary($zones));
}

if (defined('WP_CLI') && WP_CLI) {
	/**
	 * Оновлює зони доставки з карти Google My Maps.
	 *
	 * [--map=<url>]
	 * : Посилання на карту. Без нього — збережене в адмінці.
	 */
	WP_CLI::add_command('raky sync-zones', static function (array $args, array $assoc) {
		$url    = (string) ($assoc['map'] ?? (get_option(RAKY_ZONES_MAP)['url'] ?? ''));
		$result = raky_zones_sync($url);
		is_wp_error($result) ? WP_CLI::error($result->get_error_message()) : WP_CLI::success($result);
	});
}
