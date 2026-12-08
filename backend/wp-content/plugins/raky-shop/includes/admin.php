<?php
defined('ABSPATH') || exit;

add_action('admin_menu', static function () {
	add_submenu_page('woocommerce', 'Застосунок', 'Застосунок', 'manage_woocommerce', 'raky-settings', 'raky_render_settings_page');
});

/** Поля застосунку на вкладці «Основне» товару: [ключ мети, підпис, підказка]. */
function raky_product_fields(): array {
	return [
		[RAKY_META_CALIBER, 'Калібр', 'Наприклад «середні».'],
		[RAKY_META_CALIBER_HINT, 'Розмір', 'Наприклад «30–40 г».'],
		[RAKY_META_PER_KG, 'Штук у кілограмі', 'Приблизна кількість для підказки клієнту.'],
		[RAKY_META_STEP, 'Крок кількості', 'Для раків 0.5.'],
		[RAKY_META_MIN, 'Мінімальне замовлення', 'Для раків 1.'],
	];
}

add_action('woocommerce_product_options_general_product_data', static function () {
	echo '<div class="options_group">';
	woocommerce_wp_select([
		'id'          => RAKY_META_UNIT,
		'label'       => 'Одиниця застосунку',
		'options'     => raky_units(),
		'value'       => ($product = wc_get_product(get_the_ID())) ? raky_product_unit($product) : 'pcs',
		'description' => 'За цю одиницю клієнт бачить ціну, у ній рахується кількість. Для «100 г» крок 1 означає 100 г.',
		'desc_tip'    => true,
	]);
	raky_render_sky_field();
	woocommerce_wp_text_input([
		'id'          => RAKY_META_SKY_FACTOR,
		'label'       => 'Множник Skyservice',
		'placeholder' => '1',
		'description' => 'Ціна з каси множиться на це число. Наприклад 0.1, якщо в застосунку ціна за 100 г, а в касі за 1 кг.',
		'desc_tip'    => true,
	]);
	foreach (raky_product_fields() as [$key, $label, $hint]) {
		woocommerce_wp_text_input(['id' => $key, 'label' => $label, 'description' => $hint, 'desc_tip' => true]);
	}
	raky_render_flavor_rows();
	echo '</div>';
});

// «Зняти з продажу» — у блоці «Опублікувати», поруч із кнопкою «Оновити».
add_action('post_submitbox_misc_actions', static function (WP_Post $post) {
	if ($post->post_type !== 'product') {
		return;
	}
	$product = wc_get_product($post->ID);
	printf(
		'<div class="misc-pub-section"><label><input type="checkbox" name="raky_hidden" value="1"%s> <strong>Зняти з продажу</strong></label>'
		. '<p class="description" style="margin:4px 0 0">Товар зникне із сайту й застосунку, але не видалиться. Зніміть позначку, щоб повернути його.</p>',
		checked($product && raky_product_hidden_own($product), true, false)
	);
	$category = $product ? raky_product_hidden_category($product) : 0;
	if ($category) {
		printf(
			'<p class="description" style="margin:4px 0 0;color:#b32d2e">Зараз товар не продається: категорію «%s» знято з продажу.</p>',
			esc_html(get_term($category, 'product_cat')->name ?? '')
		);
	}
	echo '</div>';
});

// Позначка в списку товарів: «Назва — Знято з продажу».
add_filter('display_post_states', static function (array $states, WP_Post $post): array {
	if ($post->post_type === 'product' && ($product = wc_get_product($post))) {
		if (raky_product_hidden_own($product)) {
			$states['raky_hidden'] = 'Знято з продажу';
		} elseif (raky_product_hidden_category($product)) {
			$states['raky_hidden'] = 'Категорію знято з продажу';
		}
	}
	return $states;
}, 10, 2);

/* ---------- «Зняти з продажу» для цілої категорії ---------- */

// Галочка на сторінці редагування категорії.
add_action('product_cat_edit_form_fields', static function (WP_Term $term) {
	?>
	<tr class="form-field">
		<th scope="row">Продаж</th>
		<td>
			<input type="hidden" name="raky_category_form" value="1">
			<label><input type="checkbox" name="raky_category_hidden" value="1" <?php checked(raky_category_hidden($term->term_id)); ?>> <strong>Зняти з продажу</strong></label>
			<p class="description">Категорія з усіма товарами й підкатегоріями зникне із сайту й застосунку. Нічого не видаляється: зніміть позначку, і все повернеться як було.</p>
		</td>
	</tr>
	<?php
});

// Зберігаємо лише з повної форми: швидке редагування в списку цього поля не має.
add_action('edited_product_cat', static function (int $term_id) {
	if (empty($_POST['raky_category_form']) || ! current_user_can('manage_product_terms')) {
		return;
	}
	update_term_meta($term_id, RAKY_TERM_HIDDEN, empty($_POST['raky_category_hidden']) ? 'no' : 'yes');
});

// Стовпець «Продаж» у списку категорій: стан і кнопка, що перемикає його одним натисканням.
add_filter('manage_edit-product_cat_columns', static function (array $columns): array {
	$columns['raky_sale'] = 'Продаж';
	return $columns;
}, 20);

add_action('admin_head-edit-tags.php', static function () {
	if (($_GET['taxonomy'] ?? '') === 'product_cat') {
		echo '<style>.column-raky_sale { width: 160px; } .column-raky_sale .button { white-space: nowrap; }</style>';
	}
});

add_filter('manage_product_cat_custom_column', static function ($output, string $column, int $term_id) {
	if ($column !== 'raky_sale' || $term_id === raky_default_category()) {
		return $output;
	}
	$hidden = raky_category_hidden($term_id);
	$parent = 0;
	foreach (get_ancestors($term_id, 'product_cat', 'taxonomy') as $ancestor) {
		if (raky_category_hidden((int) $ancestor)) {
			$parent = (int) $ancestor;
			break;
		}
	}
	$url = wp_nonce_url(admin_url('admin-post.php?action=raky_toggle_category&term_id=' . $term_id), 'raky_toggle_category_' . $term_id);
	if ($hidden) {
		$state = '<span style="color:#b32d2e">Знято з продажу</span>';
	} elseif ($parent) {
		$state = '<span style="color:#b32d2e">Знято разом із «' . esc_html(get_term($parent, 'product_cat')->name) . '»</span>';
	} else {
		$state = '<span style="color:#008a20">У продажу</span>';
	}
	return $state . '<br><a class="button button-small" style="margin-top:4px" href="' . esc_url($url) . '">' . ($hidden ? 'Повернути в продаж' : 'Зняти з продажу') . '</a>';
}, 10, 3);

add_action('admin_post_raky_toggle_category', static function () {
	$term_id = absint($_GET['term_id'] ?? 0);
	check_admin_referer('raky_toggle_category_' . $term_id);
	if (! current_user_can('manage_product_terms') || ! term_exists($term_id, 'product_cat')) {
		wp_die('Недостатньо прав.');
	}
	update_term_meta($term_id, RAKY_TERM_HIDDEN, raky_category_hidden($term_id) ? 'no' : 'yes');
	do_action('litespeed_purge_all'); // сторінки сайту в кеші — щоб зміна була видна одразу
	wp_safe_redirect(wp_get_referer() ?: admin_url('edit-tags.php?taxonomy=product_cat&post_type=product'));
	exit;
});

/**
 * Позиції Skyservice товару: основна дає ціну й наявність, додаткові (рецепт) лише додають ціну.
 * Без підключення або при помилці каси поля стають прихованими й зберігають поточну прив'язку.
 */
function raky_render_sky_field(): void {
	$product_id = (int) get_the_ID();
	$main       = raky_sky_ids(get_post_meta($product_id, RAKY_META_SKY_ID, true))[0] ?? '';
	$extra      = raky_sky_ids(get_post_meta($product_id, RAKY_META_SKY_EXTRA, true));
	$label      = '<label for="raky_sky_id">Товар у Skyservice</label>';
	$hidden     = sprintf(
		'<input type="hidden" name="raky_sky_id" value="%s"><input type="hidden" name="raky_sky_extra" value="%s">',
		esc_attr($main),
		esc_attr(implode(',', $extra))
	);
	$products = raky_sky_ready() ? raky_sky_products() : null;
	if (! is_array($products)) {
		$message = $products === null
			? sprintf('Підключіть Skyservice у <a href="%s">WooCommerce → Застосунок</a>, щоб брати ціну з каси.', esc_url(admin_url('admin.php?page=raky-settings')))
			: esc_html($products->get_error_message() . ' Прив\'язку не змінено.');
		printf('<p class="form-field">%s<span>%s</span>%s</p>', $label, $message, $hidden); // phpcs:ignore WordPress.Security.EscapeOutput
		return;
	}
	echo '<p class="form-field">' . $label . '<select id="raky_sky_id" name="raky_sky_id" class="wc-enhanced-select" style="width:50%"><option value="">Не брати ціну з каси</option>'; // phpcs:ignore WordPress.Security.EscapeOutput
	raky_render_sky_options($products, $main === '' ? [] : [$main]);
	echo '</select>' . wc_help_tip('Ціна й наявність оновлюються з каси кожні 10 хвилин, тож «Звичайну ціну» вручну не змінюйте. Якщо позицію вимкнено в касі, товару в застосунку немає в наявності.') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput

	// Порожнє значення надсилається завжди: так зняття всіх додаткових позицій теж зберігається.
	echo '<p class="form-field"><label for="raky_sky_extra">Додати до ціни</label><input type="hidden" name="raky_sky_extra[]" value="">'
		. '<select id="raky_sky_extra" name="raky_sky_extra[]" multiple class="wc-enhanced-select" style="width:50%" data-placeholder="Наприклад, рецепт">'; // phpcs:ignore WordPress.Security.EscapeOutput
	raky_render_sky_options($products, $extra);
	echo '</select>' . wc_help_tip('Ціни цих позицій додаються до ціни товару, наприклад раки + рецепт. Їхня наявність у касі не враховується.') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput

	$ids = raky_sky_product_ids($product_id);
	if ($ids) {
		raky_render_sky_price($ids, raky_sky_factor(get_post_meta($product_id, RAKY_META_SKY_FACTOR, true)), $products);
	}
}

/** Позиції каси за категоріями; вибрані, яких у касі вже немає, показуються першими. */
function raky_render_sky_options(array $products, array $selected): void {
	foreach ($selected as $id) {
		if (! isset($products[$id])) {
			printf('<option value="%s" selected>Товар №%s (немає в касі)</option>', esc_attr($id), esc_html($id));
		}
	}
	$groups = [];
	foreach ($products as $product) {
		$groups[$product['category'] ?: 'Без категорії'][] = $product;
	}
	ksort($groups);
	foreach ($groups as $category => $rows) {
		printf('<optgroup label="%s">', esc_attr($category));
		foreach ($rows as $row) {
			printf(
				'<option value="%s"%s>%s — %s ₴%s%s</option>',
				esc_attr($row['id']),
				selected(in_array($row['id'], $selected, true), true, false),
				esc_html($row['name']),
				esc_html((string) $row['price']),
				esc_html($row['unit'] !== '' ? ' / ' . $row['unit'] : ''),
				$row['active'] ? '' : esc_html(' (вимкнено в касі)')
			);
		}
		echo '</optgroup>';
	}
}

/** Як складається ціна: «(1200 + 200) × 1 = 1400 ₴». Показує збережену прив'язку. */
function raky_render_sky_price(array $ids, float $factor, array $products): void {
	$parts = [];
	foreach ($ids as $id) {
		$parts[] = isset($products[$id]) && is_numeric($products[$id]['price']) ? wc_format_localized_price((string) $products[$id]['price']) : '?';
	}
	$sky     = raky_sky_combine($ids, $factor, $products);
	$formula = count($parts) > 1 ? '(' . implode(' + ', $parts) . ')' : $parts[0];
	if ($factor !== 1.0) {
		$formula .= ' × ' . wc_format_localized_decimal((string) $factor);
	}
	$result = $sky['price'] === null || $sky['missing'] ? 'ціну не визначено' : wc_format_localized_price((string) $sky['price']) . ' ₴';
	printf('<p class="form-field"><label>Ціна з каси</label><span>%s = %s</span></p>', esc_html($formula), esc_html($result));
}

/** Колонки списків у «Основне»: [назва поля, підпис над колонкою, підказка в порожньому полі, ширина]. */
function raky_option_columns(string $kind): array {
	return $kind === 'addon'
		? [
			['name', 'Назва', 'Напр. Рукавички (1 пара)', 3],
			['extra', 'Ціна за шт., ₴', '0', 1],
			['default', 'За замовч., шт.', '0', 1],
			['default_price', 'Ціна за замовч., ₴', 'як звичайна', 1],
		]
		: [
			['name', 'Назва смаку', 'Напр. Гострі', 3],
			['extra', 'Доплата за одиницю, ₴', '0', 1],
		];
}

/**
 * Рядок списку: $kind flavor (смак, доплата) або addon (додатково).
 * У «Додатково» ще кількість за замовчуванням (стільки штук уже додано, коли клієнт відкриває товар)
 * і ціна штуки в межах цієї кількості (порожньо — звичайна ціна): перший набір паличок безкоштовно, наступні — за повну ціну.
 */
function raky_option_row(string $kind, array $values = []): string {
	$html = '<div class="raky-option" style="display:flex;gap:6px;margin-bottom:6px">';
	foreach (raky_option_columns($kind) as [$field, $label, $hint, $grow]) {
		$number = $field !== 'name';
		$html  .= sprintf(
			'<input name="raky_%s_%s[]"%s placeholder="%s" title="%s" aria-label="%s" value="%s" style="flex:%d;float:none;width:auto;min-width:0">',
			esc_attr($kind),
			esc_attr($field),
			$number ? ' type="number" min="0" step="' . ($field === 'default' ? '1" max="99' : '0.01') . '"' : '',
			esc_attr($hint),
			esc_attr($label),
			esc_attr($label),
			esc_attr((string) ($values[$field] ?? '')),
			$grow
		);
	}
	return $html . '<button type="button" class="button raky-option-remove" style="flex:none" aria-label="Видалити">×</button></div>';
}

/** Підписи над колонками списку, вирівняні так само, як поля рядка. */
function raky_option_head(string $kind): string {
	$html = '<div style="display:flex;gap:6px;margin-bottom:4px;font-size:12px;color:#646970">';
	foreach (raky_option_columns($kind) as [, $label, , $grow]) {
		$html .= sprintf('<span style="flex:%d;min-width:0">%s</span>', $grow, esc_html($label));
	}
	// Місце під кнопку «×».
	return $html . '<span style="flex:none;width:30px"></span></div>';
}

/** Смаки (доплата за кілограм або штуку) і «Додатково» (ціна за штуку): окремий рядок на кожен. */
function raky_render_flavor_rows(): void {
	$product = wc_get_product(get_the_ID());
	// Нулі не показуємо: порожнє поле читається легше. Ціну за замовчуванням 0 («безкоштовно») показуємо.
	$amount = static fn ($value) => $value > 0 ? (string) $value : '';
	$lists  = [
		'flavor' => ['Смаки й доплата за одиницю', 'Додати смак', $product ? array_map(static fn ($row) => ['name' => $row['name'], 'extra' => $amount($row['extra'])], raky_product_flavors($product)) : []],
		'addon'  => [
			'Додатково: рукавички, пакети, набори. «За замовч.» — скільки штук уже додано, коли клієнт відкриває товар; «Ціна за замовч.» — ціна цих штук (0 — безкоштовно, порожньо — звичайна ціна), наступні — за звичайною',
			'Додати',
			$product ? array_map(static fn ($row) => [
				'name'          => $row['name'],
				'extra'         => $amount($row['price']),
				'default'       => $amount($row['default']),
				'default_price' => $row['default_price'] === null ? '' : (string) $row['default_price'],
			], raky_product_addons($product)) : [],
		],
	];
	foreach ($lists as $kind => [$title, $button, $rows]) {
		printf('<div class="form-field" style="padding:9px 12px"><label style="float:none;margin:0 0 6px;display:block;width:auto">%s</label>', esc_html($title));
		echo raky_option_head($kind); // phpcs:ignore WordPress.Security.EscapeOutput
		printf('<div id="raky-%s-list">', esc_attr($kind));
		foreach ($rows as $values) {
			echo raky_option_row($kind, $values); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		printf('</div><button type="button" class="button raky-option-add" data-kind="%s">%s</button></div>', esc_attr($kind), esc_html($button));
		printf('<template id="raky-%s-template">%s</template>', esc_attr($kind), raky_option_row($kind)); // phpcs:ignore WordPress.Security.EscapeOutput
	}
	?>
	<script>
	(function () {
		document.querySelectorAll('.raky-option-add').forEach(function (button) {
			var kind = button.dataset.kind;
			button.addEventListener('click', function () {
				document.getElementById('raky-' + kind + '-list').appendChild(document.getElementById('raky-' + kind + '-template').content.cloneNode(true));
			});
			document.getElementById('raky-' + kind + '-list').addEventListener('click', function (event) {
				if (event.target.classList.contains('raky-option-remove')) event.target.closest('.raky-option').remove();
			});
		});
	})();
	</script>
	<?php
}

add_action('woocommerce_admin_process_product_object', static function (WC_Product $product) {
	$product->update_meta_data(RAKY_META_HIDDEN, empty($_POST['raky_hidden']) ? 'no' : 'yes');
	$unit = sanitize_key(wp_unslash((string) ($_POST[RAKY_META_UNIT] ?? '')));
	$product->update_meta_data(RAKY_META_UNIT, isset(raky_units()[$unit]) ? $unit : 'pcs');
	// Лише цифри; основна позиція одна, додаткові без повтору основної.
	$main = isset($_POST['raky_sky_id']) ? (raky_sky_ids(wp_unslash($_POST['raky_sky_id']))[0] ?? '') : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ($main !== null) {
		$extra = array_values(array_diff(raky_sky_ids(wp_unslash($_POST['raky_sky_extra'] ?? '')), [$main])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		foreach ([RAKY_META_SKY_ID => $main, RAKY_META_SKY_EXTRA => implode(',', $extra)] as $key => $value) {
			if ($value === '') {
				$product->delete_meta_data($key);
			} else {
				$product->update_meta_data($key, $value);
			}
		}
	}
	$factor = trim((string) wp_unslash($_POST[RAKY_META_SKY_FACTOR] ?? ''));
	if ($factor === '' || raky_sky_factor($factor) === 1.0) {
		$product->delete_meta_data(RAKY_META_SKY_FACTOR);
	} else {
		$product->update_meta_data(RAKY_META_SKY_FACTOR, (string) raky_sky_factor($factor));
	}
	foreach (raky_product_fields() as [$key]) {
		$product->update_meta_data($key, sanitize_text_field(wp_unslash((string) ($_POST[$key] ?? ''))));
	}
	$names   = array_map('wp_unslash', (array) ($_POST['raky_flavor_name'] ?? []));
	$extras  = (array) ($_POST['raky_flavor_extra'] ?? []);
	$flavors = [];
	foreach ($names as $index => $name) {
		$name = sanitize_text_field((string) $name);
		if ($name !== '') {
			$flavors[] = ['name' => $name, 'extra' => max(0, (float) ($extras[$index] ?? 0))];
		}
	}
	$product->update_meta_data(RAKY_META_FLAVORS, $flavors);
	$names  = array_map('wp_unslash', (array) ($_POST['raky_addon_name'] ?? []));
	$prices   = (array) ($_POST['raky_addon_extra'] ?? []);
	$defaults = (array) ($_POST['raky_addon_default'] ?? []);
	$firsts   = (array) ($_POST['raky_addon_default_price'] ?? []);
	$addons   = [];
	foreach ($names as $index => $name) {
		$name  = sanitize_text_field((string) $name);
		$first = trim((string) ($firsts[$index] ?? ''));
		if ($name !== '') {
			$addons[] = [
				'name'          => $name,
				'price'         => max(0, (float) ($prices[$index] ?? 0)),
				'default'       => min(99, max(0, (int) ($defaults[$index] ?? 0))),
				// Порожньо — звичайна ціна; 0 — безкоштовно.
				'default_price' => $first === '' ? null : max(0, (float) $first),
			];
		}
	}
	$product->update_meta_data(RAKY_META_ADDONS, $addons);
});

/**
 * Кнопки в дереві категорій товару. «Додати підкатегорію» відкриває стандартну форму WordPress
 * із вибраною батьківською категорією, «Видалити» викликає raky_delete_category.
 */
add_action('wp_ajax_raky_delete_category', static function () {
	check_ajax_referer('raky_delete_category');
	$term_id = absint($_POST['term_id'] ?? 0);
	if (! current_user_can('delete_product_terms')) {
		wp_send_json_error('Недостатньо прав.');
	}
	if ($term_id === raky_default_category()) {
		wp_send_json_error('Розділ «Без категорії» видалити не можна.');
	}
	$result = wp_delete_term($term_id, 'product_cat');
	if (is_wp_error($result) || ! $result) {
		wp_send_json_error('Не вдалося видалити категорію.');
	}
	wp_send_json_success();
});

/** Перейменування з олівця в дереві категорій товару. */
add_action('wp_ajax_raky_rename_category', static function () {
	check_ajax_referer('raky_edit_categories');
	if (! current_user_can('edit_product_terms')) {
		wp_send_json_error('Недостатньо прав.');
	}
	$term_id = absint($_POST['term_id'] ?? 0);
	$name    = sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? '')));
	if ($name === '') {
		wp_send_json_error('Назва не може бути порожньою.');
	}
	$result = wp_update_term($term_id, 'product_cat', ['name' => $name]);
	if (is_wp_error($result)) {
		wp_send_json_error($result->get_error_code() === 'duplicate_term_slug' ? 'Категорія з такою назвою вже є.' : 'Не вдалося перейменувати категорію.');
	}
	wp_send_json_success(['name' => get_term($term_id, 'product_cat')->name]);
});

/**
 * Новий порядок категорій одного рівня після перетягування. Порядок зберігається там же, де його тримає WooCommerce
 * (поле order), тож він той самий на сторінці «Категорії» і в застосунку.
 */
add_action('wp_ajax_raky_order_categories', static function () {
	check_ajax_referer('raky_edit_categories');
	if (! current_user_can('manage_product_terms')) {
		wp_send_json_error('Недостатньо прав.');
	}
	$ids = array_values(array_filter(array_map('absint', (array) ($_POST['ids'] ?? []))));
	foreach ($ids as $index => $term_id) {
		if (term_exists($term_id, 'product_cat')) {
			update_term_meta($term_id, 'order', $index + 1);
		}
	}
	wp_send_json_success();
});

// У товарі дерево категорій лишається в справжньому порядку: позначені не підстрибують нагору.
add_filter('wp_terms_checklist_args', static function (array $args): array {
	if (($args['taxonomy'] ?? '') === 'product_cat') {
		$args['checked_ontop'] = false;
	}
	return $args;
});

add_action('admin_enqueue_scripts', static function () {
	$screen = get_current_screen();
	if (! $screen || $screen->id !== 'product') {
		return;
	}
	wp_enqueue_script('raky-admin-categories', plugins_url('assets/admin-categories.js', __DIR__), ['jquery', 'jquery-ui-sortable'], '0.4.0', true);
	wp_localize_script('raky-admin-categories', 'rakyCategories', [
		'defaultCategory' => (string) raky_default_category(),
		'deleteNonce'     => wp_create_nonce('raky_delete_category'),
		'editNonce'       => wp_create_nonce('raky_edit_categories'),
	]);
});

/** Час приготування на сторінці замовлення. Коментар клієнта WooCommerce показує сам. */
add_action('woocommerce_admin_order_data_after_order_details', static function (WC_Order $order) {
	$ready = (string) $order->get_meta('_raky_ready_at');
	$date  = $ready === '' ? false : DateTimeImmutable::createFromFormat('Y-m-d H:i', $ready, wp_timezone());
	printf(
		'<p class="form-field form-field-wide"><strong>Готуємо на:</strong> %s</p>',
		esc_html($date ? $date->format('d.m.Y H:i') : 'якнайшвидше')
	);
});

function raky_save_settings(): ?string {
	$outlets = json_decode(wp_unslash((string) ($_POST['outlets'] ?? '')), true);
	$zones   = json_decode(wp_unslash((string) ($_POST['zones'] ?? '')), true);
	if (! is_array($outlets) || ! is_array($zones)) {
		return 'Точки або зони містять некоректний JSON. Зміни не збережено.';
	}
	foreach ($zones as $zone) {
		if (count($zone['polygon'] ?? []) < 3 || ! isset($zone['id'], $zone['name'], $zone['outlet_id'], $zone['fee'], $zone['min_order'])) {
			return 'Кожна зона потребує id, name, outlet_id, fee, min_order і щонайменше 3 точки polygon.';
		}
	}
	// Телефони й соцмережі редагуються на сторінці «Сайт» (raky_save_contacts), тут лишаємо як є.
	$previous = (array) get_option('raky_settings', []);
	update_option('raky_settings', [
		'requisites'    => sanitize_textarea_field(wp_unslash((string) ($_POST['requisites'] ?? ''))),
		'support_phone' => (string) ($previous['support_phone'] ?? ''),
		'phones'        => (array) ($previous['phones'] ?? raky_contacts()['phones']),
		'socials'       => (array) ($previous['socials'] ?? array_map(static fn (array $item) => ['network' => $item['network'], 'url' => $item['url']], raky_contacts()['socials'])),
		'referral_on'   => ! empty($_POST['referral_on']),
		'referral_pct'  => max(0, min(100, (float) ($_POST['referral_pct'] ?? 0))),
		'outlets'       => $outlets,
		'zones'         => $zones,
	]);
	return null;
}

function raky_render_settings_page(): void {
	$error = null;
	$saved = false;
	if (isset($_POST['raky_save'])) {
		check_admin_referer('raky_settings');
		$error = raky_save_settings();
		$saved = $error === null;
	}
	$report = null;
	if (isset($_POST['raky_sky_action'])) {
		check_admin_referer('raky_skyservice');
		$action = sanitize_key(wp_unslash((string) $_POST['raky_sky_action']));
		if ($action === 'save' || $action === 'disconnect') {
			$_POST['sky_disconnect'] = $action === 'disconnect' ? '1' : '';
			$error = raky_sky_save_settings();
			$saved = $error === null;
		} else {
			$report = raky_sky_sync($action === 'preview');
			if (is_wp_error($report)) {
				$error  = $report->get_error_message();
				$report = null;
			} else {
				$report['preview'] = $action === 'preview';
			}
		}
	}
	$tg_chats = null;
	$notice   = null;
	if (isset($_POST['raky_tg_action'])) {
		check_admin_referer('raky_telegram');
		[$error, $notice, $tg_chats] = raky_tg_handle_form(sanitize_key(wp_unslash((string) $_POST['raky_tg_action'])));
	}
	$settings = raky_get_settings();
	$json     = JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;
	?>
	<div class="wrap">
		<h1>Налаштування застосунку</h1>
		<?php // Зупинку входу в Skyservice показує блок Skyservice, тут її не дублюємо. ?>
		<?php if ($error && $error !== raky_sky_settings()['stopped']) : ?><div class="notice notice-error"><p><?php echo esc_html($error); ?></p></div><?php endif; ?>
		<?php if ($saved) : ?><div class="notice notice-success"><p>Збережено.</p></div><?php endif; ?>
		<?php if ($notice) : ?><div class="notice notice-success"><p><?php echo esc_html($notice); ?></p></div><?php endif; ?>
		<?php raky_render_tg_section($tg_chats); ?>
		<?php raky_render_sky_section($report); ?>
		<form method="post">
			<?php wp_nonce_field('raky_settings'); ?>
			<h2>Реквізити для оплати</h2>
			<p>Клієнт бачить їх лише після підтвердження замовлення.</p>
			<textarea name="requisites" rows="6" class="large-text"><?php echo esc_textarea($settings['requisites']); ?></textarea>
			<h2>Телефони й соцмережі</h2>
			<p>Спільні для застосунку й сайту, редагуються на сторінці <a href="<?php echo esc_url(admin_url('admin.php?page=raky-site')); ?>">«Сайт» → «Контакти»</a>.</p>
			<h2>Реферальна програма</h2>
			<p><label><input type="checkbox" name="referral_on" value="1" <?php checked($settings['referral_on']); ?>> Увімкнути запрошення друзів</label></p>
			<p><label>Разова знижка кожному учаснику, %: <input type="number" name="referral_pct" min="0" max="100" step="0.5" value="<?php echo esc_attr((string) $settings['referral_pct']); ?>"></label></p>
			<p class="description">Кожен клієнт бачить у застосунку свій код. Друг вводить його в кошику на першому замовленні й отримує знижку.
				Коли замовлення друга стає «Виконано», власник коду отримує одноразовий бонус на наступне замовлення: застосунок сам підставить його в кошик.
				Скасоване замовлення бонусу не дає. Коди й бонуси видно в «Маркетинг → Купони» (починаються з RN і BONUS).</p>
			<h2>Точки (JSON)</h2>
			<textarea name="outlets" rows="12" class="large-text code"><?php echo esc_textarea(wp_json_encode($settings['outlets'], $json)); ?></textarea>
			<h2>Зони доставки (JSON)</h2>
			<p>Координати polygon — пари [широта, довгота]. Зручніше оновлювати з карти кур'єрської служби: <a href="<?php echo esc_url(admin_url('admin.php?page=raky-site#raky-zones')); ?>">«Сайт» → «Зони доставки»</a>.</p>
			<textarea name="zones" rows="16" class="large-text code"><?php echo esc_textarea(wp_json_encode($settings['zones'], $json)); ?></textarea>
			<?php submit_button('Зберегти', 'primary', 'raky_save'); ?>
		</form>
	</div>
	<?php
}

/**
 * Зберігає телефони й соцмережі (з форми сторінки «Сайт»). Повертає текст помилки або null.
 * Зберігаються в raky_settings, звідки їх бере і застосунок (/config), і сайт.
 */
function raky_save_contacts(array $raw_phones, array $networks, array $urls): ?string {
	$phones = [];
	foreach ($raw_phones as $raw) {
		$raw = trim((string) $raw);
		if ($raw === '') {
			continue;
		}
		$phone = raky_contact_phone($raw);
		if ($phone === '') {
			return sprintf('Телефон «%s» не схожий на український номер. Вкажіть у форматі +380XXXXXXXXX. Телефони й соцмережі не збережено.', $raw);
		}
		$phones[] = $phone;
	}
	if (! $phones) {
		return 'Залиште хоча б один телефон. Телефони й соцмережі не збережено.';
	}
	$socials = [];
	foreach ($urls as $index => $raw) {
		$raw     = trim((string) $raw);
		$network = (string) ($networks[$index] ?? '');
		if ($raw === '') {
			continue;
		}
		$url = esc_url_raw($raw, ['https', 'http', 'viber', 'tg']);
		if (! isset(RAKY_SOCIAL_NETWORKS[$network]) || $url === '') {
			return sprintf('Посилання «%s» некоректне. Вкажіть повну адресу, наприклад https://instagram.com/… Телефони й соцмережі не збережено.', $raw);
		}
		$socials[] = ['network' => $network, 'url' => $url];
	}
	$phones                    = array_values(array_unique($phones));
	$settings                  = (array) get_option('raky_settings', []);
	$settings['phones']        = $phones;
	$settings['support_phone'] = $phones[0];
	$settings['socials']       = $socials;
	update_option('raky_settings', $settings);
	return null;
}

/**
 * Телефони й соцмережі: рядки можна додавати й видаляти. Однакові для застосунку й сайту.
 * $name — префікс полів форми, напр. raky_site[contacts].
 */
function raky_render_contacts_fields(string $name): void {
	$contacts = raky_contacts();
	$network_select = static function (string $current) use ($name): string {
		$options = '';
		foreach (RAKY_SOCIAL_NETWORKS as $key => $label) {
			$options .= sprintf('<option value="%s"%s>%s</option>', esc_attr($key), selected($current, $key, false), esc_html($label));
		}
		return '<select name="' . esc_attr($name) . '[network][]" aria-label="Соцмережа">' . $options . '</select>';
	};
	$phone_row = static fn (string $phone): string => sprintf(
		'<p class="raky-row"><input name="%s[phones][]" class="regular-text" value="%s" placeholder="+380XXXXXXXXX" aria-label="Телефон"> <button type="button" class="button-link raky-row-remove">Видалити</button></p>',
		esc_attr($name),
		esc_attr($phone)
	);
	$social_row = static fn (string $network, string $url): string => sprintf(
		'<p class="raky-row">%s <input name="%s[url][]" type="url" class="regular-text" value="%s" placeholder="https://…" aria-label="Посилання"> <button type="button" class="button-link raky-row-remove">Видалити</button></p>',
		$network_select($network),
		esc_attr($name),
		esc_attr($url)
	);
	?>
	<h3>Телефони</h3>
	<p>Однакові в застосунку й на сайті. Перший — головний: він у шапці сайту й на кнопці «Зателефонувати».</p>
	<div class="raky-rows" data-template="<?php echo esc_attr($phone_row('')); ?>">
		<?php foreach ($contacts['phones'] as $phone) {
			echo $phone_row($phone); // phpcs:ignore WordPress.Security.EscapeOutput -- зібрано з екранованих частин
		} ?>
		<p><button type="button" class="button raky-row-add">+ Додати телефон</button></p>
	</div>
	<h3>Соцмережі</h3>
	<p>Іконки в застосунку й на сайті йдуть у цьому порядку. Telegram і Viber також відкриваються з кнопки «Запитати».</p>
	<div class="raky-rows" data-template="<?php echo esc_attr($social_row('instagram', '')); ?>">
		<?php foreach ($contacts['socials'] as $item) {
			echo $social_row($item['network'], $item['url']); // phpcs:ignore WordPress.Security.EscapeOutput -- зібрано з екранованих частин
		} ?>
		<p><button type="button" class="button raky-row-add">+ Додати соцмережу</button></p>
	</div>
	<script>
	document.querySelectorAll('.raky-rows').forEach(function (box) {
		box.addEventListener('click', function (event) {
			if (event.target.closest('.raky-row-remove')) {
				event.target.closest('.raky-row').remove();
			} else if (event.target.closest('.raky-row-add')) {
				var holder = document.createElement('div');
				holder.innerHTML = box.dataset.template;
				var row = holder.firstElementChild;
				event.target.closest('p').before(row);
				row.querySelector('input').focus();
			}
		});
	});
	</script>
	<?php
}

/** Блок Skyservice: підключення, точка, звіт про останню синхронізацію. */
function raky_render_sky_section(?array $report): void {
	$sky   = raky_sky_settings();
	$ready = raky_sky_ready();
	$last  = get_option('raky_last_sync');
	$url   = $sky['company_id'] !== '' ? sprintf('https://dashboard.skyservice.online/%s/', $sky['company_id']) : '';
	?>
	<h2>Ціни зі Skyservice</h2>
	<p>
		Ціни й наявність прив'язаних товарів оновлюються з каси кожні 10 хвилин.
		Товар прив'язується в його картці, полем «Товар у Skyservice».
	</p>
	<?php if ($sky['stopped'] !== '') : ?>
		<div class="notice notice-error inline"><p><?php echo esc_html($sky['stopped']); ?></p></div>
	<?php endif; ?>
	<form method="post">
		<?php wp_nonce_field('raky_skyservice'); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="sky_url">Адреса кабінету</label></th>
				<td>
					<input id="sky_url" name="sky_url" class="large-text" value="<?php echo esc_attr($url); ?>" placeholder="https://….dashboard.skyservice.online/…/">
					<p class="description">Скопіюйте з адресного рядка після входу в Skyservice.</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sky_login">Телефон для входу</label></th>
				<td>
					<input id="sky_login" name="sky_login" class="regular-text" inputmode="tel" autocomplete="off" value="<?php echo esc_attr($sky['login'] !== '' ? '+' . $sky['login'] : ''); ?>" placeholder="+380…">
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sky_password">Пароль Skyservice</label></th>
				<td>
					<input id="sky_password" name="sky_password" type="password" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr($sky['password'] !== '' ? 'Збережено. Порожнє поле лишає пароль' : ''); ?>">
					<p class="description">Пароль зберігається зашифрованим. Після невдалого входу синхронізація зупиняється й не повторює спроб, щоб Skyservice не заблокував вхід.</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sky_tradepoint">Точка цін</label></th>
				<td><?php raky_render_sky_tradepoints($sky, $ready); ?></td>
			</tr>
		</table>
		<p>
			<button class="button button-primary" name="raky_sky_action" value="save">Зберегти підключення</button>
			<?php if ($ready) : ?>
				<button class="button" name="raky_sky_action" value="preview">Перевірити зміни</button>
				<button class="button" name="raky_sky_action" value="sync">Синхронізувати зараз</button>
				<button class="button-link button-link-delete" name="raky_sky_action" value="disconnect" style="margin-left:10px" onclick="return confirm('Відключити Skyservice? Ціни перестануть оновлюватися з каси.')">Відключити</button>
			<?php endif; ?>
		</p>
	</form>
	<?php
	if ($report) {
		raky_render_sync_report($report, $report['preview'] ? 'Перевірка без змін' : 'Синхронізацію виконано');
	} elseif ($last) {
		if (! empty($last['error'])) {
			printf('<div class="notice notice-error inline"><p>Остання спроба %s: %s</p></div>', esc_html(wp_date('d.m.Y H:i', $last['error_at'] ?? $last['at'])), esc_html($last['error']));
		}
		if (! empty($last['report'])) {
			raky_render_sync_report($last['report'], 'Остання синхронізація ' . wp_date('d.m.Y H:i', $last['at']));
		}
	}
}

function raky_render_sky_tradepoints(array $sky, bool $ready): void {
	$points = $ready ? raky_sky_tradepoints() : [];
	if (is_wp_error($points) || ! $points) {
		printf('<input type="hidden" name="sky_tradepoint" value="%s">', esc_attr($sky['tradepoint_id']));
		echo esc_html($sky['tradepoint_name'] ?: ($ready ? 'Не вдалося отримати список точок.' : 'Спаська 47/3, обереться після підключення.'));
		return;
	}
	echo '<select id="sky_tradepoint" name="sky_tradepoint">';
	if ($sky['tradepoint_id'] === '') {
		echo '<option value="">Не вибрано</option>';
	}
	foreach ($points as $point) {
		printf('<option value="%s"%s>%s</option>', esc_attr($point['id']), selected($point['id'], $sky['tradepoint_id'], false), esc_html($point['name']));
	}
	echo '</select>';
}

function raky_render_sync_report(array $report, string $title): void {
	$updated  = $report['updated'] ?? [];
	$rejected = $report['rejected'] ?? [];
	printf(
		'<p><strong>%s.</strong> Прив\'язано товарів: %d. Змінено: %d, без змін: %d, пропущено: %d.</p>',
		esc_html($title),
		(int) ($report['linked'] ?? count($updated) + count($rejected) + (int) ($report['unchanged'] ?? 0)),
		count($updated),
		(int) ($report['unchanged'] ?? 0),
		count($rejected)
	);
	if ($updated) {
		echo '<ul style="list-style:disc;margin-left:20px">';
		foreach ($updated as $row) {
			printf(
				'<li>%s: %s → %s ₴%s</li>',
				esc_html($row['name']),
				esc_html((string) $row['old']),
				esc_html((string) $row['new']),
				$row['stock'] === 'outofstock' ? esc_html(', немає в наявності') : ''
			);
		}
		echo '</ul>';
	}
	if ($rejected) {
		echo '<p>Пропущено, перевірте вручну:</p><ul style="list-style:disc;margin-left:20px">';
		foreach ($rejected as $row) {
			printf('<li>%s: %s</li>', esc_html($row['name']), esc_html(raky_sync_reason($row)));
		}
		echo '</ul>';
	}
}

/** Кнопка «Синхронізувати» зон доставки (сторінка «Сайт»). */
add_action('admin_post_raky_zones_sync', static function () {
	if (! current_user_can('manage_woocommerce')) {
		wp_die('Недостатньо прав.');
	}
	check_admin_referer('raky_zones_sync');
	$url    = esc_url_raw(trim(wp_unslash((string) ($_POST['zones_map_url'] ?? ''))));
	$map    = (array) get_option(RAKY_ZONES_MAP, []);
	update_option(RAKY_ZONES_MAP, ['url' => $url] + $map, false);
	$result = raky_zones_sync($url);
	set_transient('raky_zones_msg_' . get_current_user_id(), is_wp_error($result)
		? ['error', $result->get_error_message()]
		: ['success', $result], MINUTE_IN_SECONDS);
	wp_safe_redirect(admin_url('admin.php?page=raky-site#raky-zones'));
	exit;
});

/** Блок «Зони доставки» на сторінці «Сайт»: посилання на карту й ручна синхронізація. */
function raky_render_zones_sync_box(): void {
	$map     = (array) get_option(RAKY_ZONES_MAP, []);
	$message = get_transient('raky_zones_msg_' . get_current_user_id());
	if ($message) {
		delete_transient('raky_zones_msg_' . get_current_user_id());
	}
	$synced = (int) ($map['synced_at'] ?? 0);
	?>
	<h2 class="title" id="raky-zones">Зони доставки</h2>
	<?php if (is_array($message)) : ?>
		<div class="notice notice-<?php echo esc_attr($message[0]); ?> inline"><p><?php echo esc_html($message[1]); ?></p></div>
	<?php endif; ?>
	<p>Зони й ціни доставки беруться з карти кур'єрської служби в Google My Maps. Коли служба змінить карту, натисніть «Синхронізувати»: сайт і застосунок одразу візьмуть нові зони.
		Ціна кожної зони — з її назви на карті, наприклад «Доставка 140 грн». Карта має бути відкрита для всіх, у кого є посилання.</p>
	<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
		<input type="hidden" name="action" value="raky_zones_sync">
		<?php wp_nonce_field('raky_zones_sync'); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="raky-zones-url">Посилання на карту</label></th>
				<td>
					<input id="raky-zones-url" type="url" name="zones_map_url" value="<?php echo esc_attr((string) ($map['url'] ?? '')); ?>" class="large-text" placeholder="https://www.google.com/maps/d/edit?mid=…">
					<p class="description">Зараз: <?php echo esc_html(raky_zones_summary(raky_get_settings()['zones'])); ?>.
						<?php echo $synced ? esc_html('Остання синхронізація: ' . wp_date('d.m.Y H:i', $synced) . '.') : 'Ще не синхронізували.'; ?></p>
				</td>
			</tr>
		</table>
		<?php submit_button('Синхронізувати', 'secondary', 'submit', false); ?>
	</form>
	<?php
}
