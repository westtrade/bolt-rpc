<?php

declare(strict_types=1);

/**
 * Песочница JSON-RPC: список методов, форма по схеме и живой вызов.
 *
 * Страница ничего не знает о методах: она берёт спецификацию и рисует по ней
 * форму — поля, подписи, обязательность, подсказки. Тот же файл читает
 * сервер, поэтому форма и проверка не расходятся: новое поле появляется в
 * песочнице само.
 *
 * Вызов уходит на адрес из `config['rpc']['endpoint']` тем же fetch-ом, что и
 * у внешнего клиента: токен в заголовке `Authorization`, тело — JSON-RPC.
 *
 * Страница самостоятельная: свои стили и скрипт, без Tailwind и Alpine. Если
 * проект хочет песочницу в своём макете — задайте `config['rpc']['layout']`
 * (имя шаблона Plates), и страница отрисуется в секцию `body`.
 *
 * Адрес — `/rpc-console`, а не `/rpc`: `public/rpc.php` перехватывает `/rpc`
 * раньше роутера (`Kernel::endpointFile()` ищет PHP-файл в docroot), и
 * песочница оказалась бы недоступна в самой обычной раскладке проекта.
 *
 * @var array<string,mixed> $route
 */

use BoltRpc\Config;
use BoltRpc\Server;

$config = Config::current();
$spec = Server::spec();

$methods = is_array($spec['methods'] ?? null) ? $spec['methods'] : [];
$endpoint = (string) ($spec['endpoint'] ?? $config->endpoint());
// Тот же адрес, что регистрирует bundle.php: по нему отдаётся OpenRPC.
$openrpc = $config->openrpc();
$title = (string) ($spec['title'] ?? $config->title());
$description = (string) ($spec['description'] ?? '');
$version = (string) ($spec['version'] ?? Server::VERSION);

// Методы группируются по префиксу: `day.addRow` → группа «day». Так список
// читается как оглавление, а не как алфавитная свалка.
$groups = [];

foreach ($methods as $name => $entry) {
	$name = (string) $name;
	$prefix = str_contains($name, '.') ? explode('.', $name, 2)[0] : 'other';
	$groups[$prefix][] = ['name' => $name] + (is_array($entry) ? $entry : []);
}

$write = 0;

foreach ($methods as $entry) {
	if (is_array($entry) && ($entry['write'] ?? false) === true) {
		$write++;
	}
}

$layout = $config->layout();

if ($layout !== null) {
	$this->layout($layout, ['title' => $title]);
	$this->start('body');
} else {
	echo "<!doctype html>\n<html lang=\"ru\">\n<head>\n<meta charset=\"utf-8\">\n"
		. "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
		. '<title>' . $this->e($title) . "</title>\n</head>\n<body class=\"rpc-page\">\n";
}
?>
<!-- Спецификация для песочницы: атрибут `inline` обязателен — Bolt вырезает
     теги стилей и скриптов из шаблонов (см. extract_assets), оставляя только
     помеченные `inline` или со ссылкой в `src`. -->
<style inline>
	.rpc-page { margin: 0; background: #f6f7f9; color: #1f2328; font: 14px/1.5 -apple-system, "Segoe UI", Roboto, sans-serif; }
	.rpc { max-width: 1180px; margin: 0 auto; padding: 24px 16px 48px; }
	.rpc-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px; margin-bottom: 20px; }
	.rpc-head h1 { margin: 0; font-size: 22px; }
	.rpc-head p { margin: 2px 0 0; color: #6b7280; font-size: 13px; }
	.rpc-meta { color: #9ca3af; font-size: 12px; margin-top: 4px; }
	.rpc-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 8px; }
	.rpc-tools .rpc-plain { padding-left: 0; }
	.rpc-link { text-decoration: none; }
	.rpc-token { width: 100%; max-width: 340px; }
	.rpc-token label { display: block; font-size: 12px; color: #6b7280; margin-bottom: 4px; }
	.rpc-token input { width: 100%; box-sizing: border-box; padding: 7px 10px; border: 1px solid #d1d5db; border-radius: 8px; font: 12px/1.4 ui-monospace, monospace; }
	.rpc-token p { margin: 4px 0 0; font-size: 11px; color: #9ca3af; }
	.rpc-body { display: flex; gap: 20px; align-items: flex-start; }
	.rpc-list { flex: 0 0 240px; position: sticky; top: 16px; }
	.rpc-group { margin-bottom: 14px; }
	.rpc-group-title { padding: 0 8px; margin-bottom: 4px; font-size: 11px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: #9ca3af; }
	.rpc-list button { display: flex; width: 100%; align-items: center; justify-content: space-between; gap: 6px; padding: 6px 8px; border: 0; border-radius: 8px; background: none; color: #4b5563; font: inherit; font-size: 13px; text-align: left; cursor: pointer; }
	.rpc-list button:hover { background: #eceef1; }
	.rpc-list button[aria-current="true"] { background: #e3edff; color: #1d4ed8; font-weight: 500; }
	.rpc-list .rpc-tag { flex: 0 0 auto; padding: 0 5px; border-radius: 4px; background: #fdf3d7; color: #a16207; font-size: 10px; font-weight: 500; }
	.rpc-detail { flex: 1 1 auto; min-width: 0; }
	.rpc-card { border: 1px solid #e5e7eb; border-radius: 12px; background: #fff; box-shadow: 0 1px 2px rgb(16 24 40 / .04); }
	.rpc-card + .rpc-card { margin-top: 16px; }
	.rpc-card-head { padding: 12px 16px; border-bottom: 1px solid #f1f2f4; }
	.rpc-card-head h2 { display: inline; margin: 0; font-size: 16px; }
	.rpc-card-head code { margin-left: 6px; color: #9ca3af; font-size: 12px; }
	.rpc-card-head p { margin: 4px 0 0; color: #6b7280; font-size: 13px; }
	.rpc-card-body { padding: 12px 16px; }
	.rpc-card-title { margin: 0 0 8px; font-size: 11px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: #9ca3af; }
	.rpc-fields { display: grid; gap: 12px; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); }
	.rpc-field label { display: block; margin-bottom: 4px; font-size: 12px; color: #4b5563; }
	.rpc-field .rpc-name { margin-left: 4px; color: #b6bcc4; font: 11px ui-monospace, monospace; }
	.rpc-field .rpc-req { color: #dc2626; }
	.rpc-field input, .rpc-field select { width: 100%; box-sizing: border-box; padding: 7px 10px; border: 1px solid #d1d5db; border-radius: 8px; background: #fff; font: inherit; font-size: 13px; }
	.rpc-field input:focus, .rpc-field select:focus { outline: 2px solid #bfd3ff; border-color: #93b4f7; }
	.rpc-field .rpc-hint { margin: 4px 0 0; font-size: 11px; color: #9ca3af; }
	.rpc-empty { margin: 0; color: #9ca3af; font-size: 12px; }
	.rpc-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 12px 16px; border-top: 1px solid #f1f2f4; }
	.rpc-run { padding: 7px 14px; border: 0; border-radius: 8px; background: #2563eb; color: #fff; font: inherit; font-size: 13px; font-weight: 500; cursor: pointer; }
	.rpc-run:hover { background: #1d4ed8; }
	.rpc-run:disabled { opacity: .5; cursor: default; }
	.rpc-plain { padding: 6px 10px; border: 0; border-radius: 8px; background: none; color: #6b7280; font: inherit; font-size: 13px; cursor: pointer; }
	.rpc-plain:hover { background: #f1f2f4; }
	.rpc-note { color: #9ca3af; font-size: 11px; }
	.rpc-out { margin: 0; max-height: 380px; overflow: auto; padding: 12px 16px; font: 11px/1.6 ui-monospace, monospace; color: #374151; white-space: pre-wrap; word-break: break-word; }
	.rpc-out-head { display: flex; align-items: center; justify-content: space-between; padding: 8px 16px; border-bottom: 1px solid #f1f2f4; }
	.rpc-status { font-size: 11px; color: #059669; }
	.rpc-status[data-failed="true"] { color: #dc2626; }
	.rpc-hidden { display: none; }
	@media (max-width: 860px) {
		.rpc-body { display: block; }
		.rpc-list { position: static; margin-bottom: 16px; }
	}
</style>
<script inline type="application/json" id="rpc-spec"><?= json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

<div class="rpc" data-endpoint="<?= $this->e($endpoint) ?>" data-realm="<?= $this->e($config->realm()) ?>">
	<div class="rpc-head">
		<div>
			<h1><?= $this->e($title) ?></h1>
			<p><?= $this->e($description) ?></p>
			<div class="rpc-meta">
				Методов: <?= count($methods) ?>, из них пишущих: <?= $write ?> · версия <?= $this->e($version) ?> · POST <?= $this->e($endpoint) ?>
			</div>
			<div class="rpc-tools">
				<button type="button" class="rpc-plain" id="rpc-download">Скачать спецификацию</button>
				<?php if ($openrpc !== null): ?>
					<a class="rpc-plain rpc-link" href="/<?= $this->e(trim($openrpc, '/')) ?>" download="openrpc.json">Скачать OpenRPC</a>
				<?php endif; ?>
				<span class="rpc-note">JSON — тот же контракт, что читает сервер; OpenRPC — для генераторов клиентов</span>
			</div>
		</div>

		<div class="rpc-token">
			<label for="rpc-token">Токен</label>
			<input id="rpc-token" type="password" autocomplete="off" placeholder="не обязателен, если вход выполнен">
			<p>Уходит заголовком <code>Authorization: Bearer</code>. Без токена запрос идёт без доступа — если проект так разрешает.</p>
		</div>
	</div>

	<div class="rpc-body">
		<aside class="rpc-list" id="rpc-list">
			<?php foreach ($groups as $prefix => $items): ?>
				<div class="rpc-group">
					<div class="rpc-group-title"><?= $this->e((string) $prefix) ?></div>
					<?php foreach ($items as $item): ?>
						<button type="button" data-method="<?= $this->e($item['name']) ?>">
							<span><?= $this->e((string) ($item['title'] ?? $item['name'])) ?></span>
							<?php if (($item['write'] ?? false) === true): ?>
								<span class="rpc-tag">пишет</span>
							<?php endif; ?>
						</button>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>
		</aside>

		<section class="rpc-detail">
			<div class="rpc-card">
				<div class="rpc-card-head">
					<h2 id="rpc-title"></h2>
					<code id="rpc-name"></code>
					<p id="rpc-description"></p>
				</div>

				<div class="rpc-card-body">
					<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:8px">
						<h3 class="rpc-card-title" style="margin:0">Параметры</h3>
						<button type="button" class="rpc-plain" id="rpc-example" hidden>Подставить пример</button>
					</div>
					<p class="rpc-empty" id="rpc-no-fields" hidden>У метода нет параметров.</p>
					<div class="rpc-fields" id="rpc-fields"></div>
				</div>

				<div class="rpc-actions">
					<button type="button" class="rpc-run" id="rpc-run">Выполнить</button>
					<button type="button" class="rpc-plain" id="rpc-clear">Очистить</button>
					<span class="rpc-note">POST <?= $this->e($endpoint) ?></span>
				</div>
			</div>

			<div class="rpc-card rpc-hidden" id="rpc-response">
				<div class="rpc-out-head">
					<h3 class="rpc-card-title" style="margin:0">Ответ</h3>
					<span class="rpc-status" id="rpc-status"></span>
				</div>
				<pre class="rpc-out" id="rpc-body"></pre>
			</div>

			<div class="rpc-card">
				<div class="rpc-out-head">
					<h3 class="rpc-card-title" style="margin:0">Из терминала</h3>
					<button type="button" class="rpc-plain" id="rpc-copy">Скопировать</button>
				</div>
				<pre class="rpc-out" id="rpc-curl"></pre>
			</div>
		</section>
	</div>
</div>

<script inline>
(function () {
	'use strict';

	var root = document.querySelector('.rpc');
	var endpoint = root.dataset.endpoint;
	var specNode = document.getElementById('rpc-spec');
	var spec = {};

	try {
		spec = JSON.parse(specNode.textContent || '{}');
	} catch (error) {
		spec = {};
	}

	var methods = spec.methods || {};
	var active = '';
	var values = {};
	var busy = false;

	var list = document.getElementById('rpc-list');
	var fields = document.getElementById('rpc-fields');
	var titleNode = document.getElementById('rpc-title');
	var nameNode = document.getElementById('rpc-name');
	var descriptionNode = document.getElementById('rpc-description');
	var noFields = document.getElementById('rpc-no-fields');
	var exampleButton = document.getElementById('rpc-example');
	var runButton = document.getElementById('rpc-run');
	var clearButton = document.getElementById('rpc-clear');
	var responseCard = document.getElementById('rpc-response');
	var responseBody = document.getElementById('rpc-body');
	var statusNode = document.getElementById('rpc-status');
	var curlNode = document.getElementById('rpc-curl');
	var copyButton = document.getElementById('rpc-copy');
	var tokenNode = document.getElementById('rpc-token');
	var downloadButton = document.getElementById('rpc-download');

	function entry() {
		return methods[active] || {};
	}

	function schema() {
		var params = entry().params;

		return params && typeof params === 'object' ? params : {};
	}

	function fieldsOf() {
		var properties = schema().properties || {};
		var required = Array.isArray(schema().required) ? schema().required : [];

		return Object.keys(properties).map(function (name) {
			var field = properties[name] || {};

			return {
				name: name,
				title: field.title || name,
				type: field.type || 'string',
				required: required.indexOf(name) !== -1,
				values: Array.isArray(field.enum) ? field.enum : [],
				hint: field.description || ''
			};
		});
	}

	function label(text, name, required) {
		var node = document.createElement('label');
		node.textContent = text;

		if (required) {
			var star = document.createElement('span');
			star.className = 'rpc-req';
			star.textContent = ' *';
			node.appendChild(star);
		}

		var code = document.createElement('span');
		code.className = 'rpc-name';
		code.textContent = name;
		node.appendChild(code);

		return node;
	}

	function inputFor(field) {
		if (field.values.length > 0) {
			var select = document.createElement('select');

			field.values.forEach(function (option) {
				var item = document.createElement('option');
				item.value = String(option);
				item.textContent = String(option);
				select.appendChild(item);
			});

			return select;
		}

		if (field.type === 'boolean') {
			var checkbox = document.createElement('input');
			checkbox.type = 'checkbox';

			return checkbox;
		}

		var input = document.createElement('input');
		input.type = field.type === 'number' || field.type === 'integer' ? 'number' : 'text';

		if (field.type === 'number') {
			input.step = 'any';
		}

		return input;
	}

	function render() {
		titleNode.textContent = entry().title || active;
		nameNode.textContent = active;
		descriptionNode.textContent = entry().description || '';

		fields.textContent = '';
		var list_ = fieldsOf();

		noFields.hidden = list_.length > 0;

		list_.forEach(function (field) {
			var wrap = document.createElement('div');
			wrap.className = 'rpc-field';
			wrap.appendChild(label(field.title, field.name, field.required));

			var input = inputFor(field);
			input.dataset.field = field.name;
			input.dataset.type = field.type;

			if (values[field.name] !== undefined) {
				if (input.type === 'checkbox') {
					input.checked = values[field.name] === true;
				} else {
					input.value = String(values[field.name]);
				}
			}

			wrap.appendChild(input);

			if (field.hint !== '') {
				var hint = document.createElement('p');
				hint.className = 'rpc-hint';
				hint.textContent = field.hint;
				wrap.appendChild(hint);
			}

			fields.appendChild(wrap);
		});

		exampleButton.hidden = !Array.isArray(entry().examples) || entry().examples.length === 0;

		Array.prototype.forEach.call(list.querySelectorAll('button'), function (button) {
			button.setAttribute('aria-current', button.dataset.method === active ? 'true' : 'false');
		});

		updateCurl();
	}

	function collect() {
		var params = {};
		var list_ = fieldsOf();

		list_.forEach(function (field) {
			var input = fields.querySelector('[data-field="' + field.name + '"]');

			if (!input) {
				return;
			}

			if (input.type === 'checkbox') {
				if (input.checked) {
					params[field.name] = true;
				}

				return;
			}

			var raw = input.value.trim();

			if (raw === '') {
				return;
			}

			params[field.name] = field.type === 'number' || field.type === 'integer' ? Number(raw) : raw;
		});

		return params;
	}

	function payload() {
		return { jsonrpc: '2.0', id: Date.now(), method: active, params: collect() };
	}

	function updateCurl() {
		var token = tokenNode.value.trim();
		var lines = [
			'curl -sS ' + endpoint + ' \\',
			"  -H 'Content-Type: application/json' \\"
		];

		if (token !== '') {
			lines.push("  -H 'Authorization: Bearer " + token + "' \\");
		}

		lines.push("  -d '" + JSON.stringify(payload()) + "'");

		curlNode.textContent = lines.join('\n');
	}

	function show(status, text, failed, elapsed) {
		responseCard.classList.remove('rpc-hidden');
		responseBody.textContent = text;
		statusNode.textContent = status + ' · ' + elapsed + ' мс';
		statusNode.dataset.failed = failed ? 'true' : 'false';
	}

	function send() {
		if (busy || active === '') {
			return;
		}

		busy = true;
		runButton.disabled = true;
		runButton.textContent = 'Отправляю…';

		var started = performance.now();
		var token = tokenNode.value.trim();
		var headers = { 'Content-Type': 'application/json' };

		if (token !== '') {
			headers.Authorization = 'Bearer ' + token;
		}

		fetch(endpoint, { method: 'POST', headers: headers, body: JSON.stringify(payload()) })
			.then(function (response) {
				return response.text().then(function (text) {
					return { status: response.status, text: text };
				});
			})
			.then(function (result) {
				var body = result.text;
				var parsed = null;

				try {
					parsed = JSON.parse(body);
				} catch (error) {
					parsed = null;
				}

				show(
					result.status,
					parsed === null ? body : JSON.stringify(parsed, null, 2),
					parsed !== null && parsed.error !== undefined,
					Math.round(performance.now() - started)
				);
			})
			.catch(function (error) {
				show('сеть', String(error), true, Math.round(performance.now() - started));
			})
			.then(function () {
				busy = false;
				runButton.disabled = false;
				runButton.textContent = 'Выполнить';
			});
	}

	function select(name) {
		active = name;
		values = {};

		var examples = entry().examples;

		if (Array.isArray(examples) && examples.length > 0 && examples[0] && typeof examples[0] === 'object') {
			values = examples[0];
		}

		render();
	}

	list.addEventListener('click', function (event) {
		var button = event.target.closest('button[data-method]');

		if (button) {
			select(button.dataset.method);
		}
	});

	runButton.addEventListener('click', send);

	clearButton.addEventListener('click', function () {
		values = {};
		render();
	});

	fields.addEventListener('input', updateCurl);
	fields.addEventListener('change', updateCurl);
	tokenNode.addEventListener('input', updateCurl);

	exampleButton.addEventListener('click', function () {
		var examples = entry().examples;

		if (Array.isArray(examples) && examples.length > 0) {
			values = examples[0] || {};
			render();
		}
	});

	// Спецификация скачивается тем же JSON, из которого нарисована страница:
	// встроенные `system.*` уже подмешаны, то есть это ровно тот контракт,
	// который проверяет сервер. Исходный YAML лежит в репозитории проекта —
	// его правят там, а сюда приходят посмотреть, что получилось.
	downloadButton.addEventListener('click', function () {
		var blob = new Blob([JSON.stringify(spec, null, 2) + '\n'], { type: 'application/json;charset=utf-8' });
		var url = URL.createObjectURL(blob);
		var link = document.createElement('a');

		link.href = url;
		link.download = 'rpc-spec.json';
		document.body.appendChild(link);
		link.click();
		link.remove();

		setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
	});

	copyButton.addEventListener('click', function () {
		var text = curlNode.textContent || '';

		if (navigator.clipboard) {
			navigator.clipboard.writeText(text);
		}
	});

	var first = Object.keys(methods)[0];

	if (first) {
		select(first);
	}
})();
</script>
<?php
if ($layout === null) {
	echo "</body>\n</html>\n";
} else {
	$this->end();
}
