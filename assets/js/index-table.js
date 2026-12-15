document.addEventListener('DOMContentLoaded', () => {
	const table = document.getElementById('div-index-table');
	if (!table) return;

	const tbody = table.querySelector('tbody');
	const filterButtons = document.querySelectorAll('.div-pill');
	const searchInput = document.getElementById('div-search-input');
	const emptyState = document.getElementById('div-empty-state');
	const headers = table.querySelectorAll('thead th[data-sort]');

	let activeDriver = 'all';
	let searchQuery = '';
	let sortState = { key: 'rank', asc: true };

	function applyFilters() {
		const dataRows = Array.from(tbody.querySelectorAll('tr.div-row'));
		let visibleCount = 0;

		dataRows.forEach((row) => {
			const rowId = row.dataset.rowId;
			const drawer = document.getElementById(`drawer-${rowId}`);
			const matchesDriver = activeDriver === 'all' || row.dataset.driver === activeDriver;
			const matchesSearch = !searchQuery || (row.dataset.search || '').includes(searchQuery);
			const isVisible = matchesDriver && matchesSearch;

			row.hidden = !isVisible;
			if (!isVisible && drawer) {
				drawer.hidden = true;
				const btn = row.querySelector('.div-inspect-btn');
				if (btn) btn.setAttribute('aria-expanded', 'false');
			}

			if (isVisible) visibleCount++;
		});

		if (emptyState) {
			emptyState.hidden = visibleCount > 0;
		}
	}

	// Driver pill filtering
	filterButtons.forEach((btn) => {
		btn.addEventListener('click', () => {
			filterButtons.forEach((b) => b.classList.remove('is-active'));
			btn.classList.add('is-active');
			activeDriver = btn.dataset.driver || 'all';
			applyFilters();
		});
	});

	// Instant search input
	if (searchInput) {
		searchInput.addEventListener('input', (e) => {
			searchQuery = e.target.value.trim().toLowerCase();
			applyFilters();
		});
	}

	// Column sorting (keeps each drawer paired with its parent row)
	headers.forEach((th) => {
		th.addEventListener('click', () => {
			const key = th.dataset.sort;
			if (!key) return;

			sortState.asc = sortState.key === key ? !sortState.asc : true;
			sortState.key = key;

			const pairs = Array.from(tbody.querySelectorAll('tr.div-row')).map((row) => ({
				row,
				drawer: document.getElementById(`drawer-${row.dataset.rowId}`),
			}));

			pairs.sort((a, b) => {
				const valA = a.row.dataset[key] || '';
				const valB = b.row.dataset[key] || '';
				const numA = parseFloat(valA);
				const numB = parseFloat(valB);

				let comparison = 0;
				if (!Number.isNaN(numA) && !Number.isNaN(numB)) {
					comparison = numA - numB;
				} else {
					comparison = valA.localeCompare(valB);
				}

				return sortState.asc ? comparison : -comparison;
			});

			pairs.forEach(({ row, drawer }) => {
				tbody.appendChild(row);
				if (drawer) tbody.appendChild(drawer);
			});
		});
	});

	// Accordion drawer toggles & BBOX copy buttons
	tbody.addEventListener('click', (e) => {
		const inspectBtn = e.target.closest('.div-inspect-btn');
		if (inspectBtn) {
			const drawerId = inspectBtn.getAttribute('aria-controls');
			const drawer = document.getElementById(drawerId);
			if (!drawer) return;

			const isExpanded = inspectBtn.getAttribute('aria-expanded') === 'true';
			inspectBtn.setAttribute('aria-expanded', String(!isExpanded));
			drawer.hidden = isExpanded;
			return;
		}

		const copyBtn = e.target.closest('.div-copy-btn');
		if (copyBtn && navigator.clipboard) {
			const text = copyBtn.dataset.copy || '';
			navigator.clipboard.writeText(text).then(() => {
				const orig = copyBtn.textContent;
				copyBtn.textContent = 'Copied';
				setTimeout(() => {
					copyBtn.textContent = orig;
				}, 1500);
			});
		}
	});
});