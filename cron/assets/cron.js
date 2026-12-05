document.addEventListener('DOMContentLoaded', () => {
	const searchInput = document.querySelector('#schedule-search');

	if (!searchInput) {
		return;
	}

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
});
