(() => {
	'use strict';

	const scale = 1000000;
	const asMg = value => {
		const text = String(value).trim().replace(',', '.');
		return /^(?:[0-9]{1,6}(?:\.[0-9]{1,6})?|\.[0-9]{1,6})$/.test(text)
			? Math.round(Number(text) * scale) : 0;
	};
	const asKg = mg => Number((mg / scale).toFixed(6)).toString();

	function setup(root) {
		const options = JSON.parse(root.dataset.wssWeight);
		const input = root.querySelector('.wss-weight-input');
		const form = root.closest('form');
		const count = root.querySelector('.wss-weight-count') || form?.querySelector('[name="quantity"]');
		const message = root.querySelector('.wss-weight-message');
		const result = root.querySelector('.wss-weight-result');
		const measurements = root.querySelectorAll('[name="weight_needed"],[name="_measurement_needed"]');
		const [min, max, step] = [options.min, options.max, options.step].map(asMg);
		const decimal = kg => kg.replace('.', options.separator);
		let price = options.price;

		function currency(number) {
			const places = Math.max(0, Math.min(20, options.decimals));
			const [whole, fraction] = (number + Number.EPSILON * number).toFixed(places).split('.');
			const amount = whole.replace(/\B(?=(\d{3})+(?!\d))/g, () => options.thousands)
				+ (fraction ? options.separator + fraction : '');
			return options.format.replace('%1$s', () => options.symbol).replace('%2$s', amount);
		}

		function refresh() {
			const weight = asMg(input.value);
			const qty = count ? Number(count.value) : 1;
			const valid = weight > 0 && weight >= min && weight <= max && (weight - min) % step === 0;
			const ready = valid && Number.isSafeInteger(qty) && qty > 0;
			const kg = asKg(weight);
			input.setCustomValidity(valid ? '' : options.invalid);
			input.setAttribute('aria-invalid', String(!valid));
			if (valid) input.defaultValue = kg;
			measurements.forEach(field => { field.value = valid ? kg : ''; });
			message.textContent = !ready ? options.invalid : price === null ? options.choose : '';
			result.hidden = !ready || price === null;
			if (result.hidden) return;
			result.querySelector('strong').textContent = currency(price * weight * qty / scale);
			result.querySelector('small').textContent = currency(price) + ' / ' + options.unit
				+ ' × ' + decimal(kg) + ' ' + options.unit + ' × ' + qty;
		}

		root.querySelectorAll('[data-wss-step]').forEach(button => {
			button.addEventListener('click', () => {
				const next = asMg(input.value) + Number(button.dataset.wssStep) * step;
				const aligned = min + Math.round((next - min) / step) * step;
				input.value = decimal(asKg(Math.max(min, Math.min(max - (max - min) % step, aligned))));
				input.dispatchEvent(new Event('input', { bubbles: true }));
			});
		});
		[input, count].filter(Boolean).forEach(field => {
			field.addEventListener('input', refresh);
			field.addEventListener('change', refresh);
		});
		form?.addEventListener('reset', () => setTimeout(refresh, 0));
		if (form && window.jQuery) {
			window.jQuery(form)
				.on('found_variation.wssWeight', (_event, variation) => {
					price = Number(variation.display_price);
					refresh();
				})
				.on('reset_data.wssWeight', () => { price = options.price; refresh(); })
				.on('change.wssWeight', '[name="quantity"]', refresh);
		}
		refresh();
	}

	const start = () => document.querySelectorAll('[data-wss-weight]').forEach(setup);
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start, { once: true });
	} else {
		start();
	}
})();
