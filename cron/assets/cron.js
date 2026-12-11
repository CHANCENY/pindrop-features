document.addEventListener('DOMContentLoaded', () => {
	const searchInput = document.querySelector('#schedule-search');

	if (searchInput) {
		const rows = Array.from(document.querySelectorAll('[data-schedule-row]'));
		const noResults = document.querySelector('.schedule-no-results');

		searchInput.addEventListener('input', () => {
			const query = searchInput.value.trim().toLocaleLowerCase();
			let visibleCount = 0;

			rows.forEach((row) => {
				const matches = row.textContent.toLocaleLowerCase().includes(query);
				row.hidden = !matches;
				if (matches) {
					visibleCount += 1;
				}
			});

			if (noResults) {
				noResults.hidden = visibleCount > 0 || rows.length === 0;
			}
		});
	}

	const expressionInput = document.querySelector('#cron-expression');
	const expressionHint = document.querySelector('#cron-expression-hint');
	const presets = Array.from(document.querySelectorAll('[data-cron-expression]'));

	if (!expressionInput || presets.length === 0) {
		return;
	}

	const updatePresetState = () => {
		const selectedPreset = presets.find((preset) => (
			preset.dataset.cronExpression === expressionInput.value.trim()
		));

		presets.forEach((preset) => {
			preset.setAttribute('aria-pressed', String(preset === selectedPreset));
		});

		if (expressionHint) {
			expressionHint.textContent = selectedPreset
				? `→ ${selectedPreset.dataset.cronDescription}`
				: 'Custom cron expression';
		}
	};

	expressionInput.addEventListener('input', updatePresetState);
	presets.forEach((preset) => {
		preset.addEventListener('click', () => {
			expressionInput.value = preset.dataset.cronExpression;
			updatePresetState();
			expressionInput.focus();
		});
	});

	updatePresetState();
});
