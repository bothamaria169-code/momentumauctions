<?php
// Shared search/filter section - included by index.php, auctions.php, and
// upcoming-auctions.php so the design and behaviour stay identical everywhere.
//
// Expects the including page to have already defined:
//   $makes, $years                         (arrays for the dropdowns)
//   $selectedMake, $search, $minPrice, $maxPrice,
//   $selectedYear, $selectedFuelType, $selectedTransmission, $sortBy
//   $searchFormAction                      (e.g. 'auctions.php')
//   $sortOptions                           (['value' => 'Label', ...])
//   safeOutput()                           (already defined identically on each page)

$hasActiveFilters = $selectedMake || $search || $minPrice !== '' || $maxPrice !== ''
    || $selectedYear !== '' || $selectedFuelType !== '' || $selectedTransmission !== '';
?>
<div class="search-section">
    <form method="GET" action="<?= htmlspecialchars($searchFormAction) ?>" id="searchForm" autocomplete="off">
        <div class="search-filter-grid">
            <div class="form-group">
                <label for="make-select"><i class="fas fa-industry"></i> Vehicle Make</label>
                <select name="make" id="make-select">
                    <option value="">All Makes</option>
                    <?php foreach ($makes as $makeOption): ?>
                        <option value="<?= htmlspecialchars($makeOption['id']) ?>"
                                <?= ($selectedMake == $makeOption['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($makeOption['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group search-with-suggestions">
                <label for="search-text"><i class="fas fa-search"></i> Search Text</label>
                <input type="text" name="search" id="search-text" placeholder="Enter model, year, or description..." value="<?= htmlspecialchars($search) ?>">
                <div id="search-suggestions" class="search-suggestions" hidden></div>
            </div>
            <div class="form-group">
                <label for="year-select"><i class="fas fa-calendar"></i> Year</label>
                <select name="year" id="year-select">
                    <option value="">Any Year</option>
                    <?php foreach ($years as $yearOption): ?>
                        <option value="<?= htmlspecialchars($yearOption) ?>" <?= ((string) $selectedYear === (string) $yearOption) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($yearOption) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="fuel-type-select"><i class="fas fa-gas-pump"></i> Fuel Type</label>
                <select name="fuel_type" id="fuel-type-select">
                    <option value="">Any Fuel Type</option>
                    <?php foreach (['petrol' => 'Petrol', 'diesel' => 'Diesel', 'electric' => 'Electric', 'hybrid' => 'Hybrid'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= ($selectedFuelType === $value) ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="transmission-select"><i class="fas fa-cogs"></i> Transmission</label>
                <select name="transmission" id="transmission-select">
                    <option value="">Any Transmission</option>
                    <?php foreach (['manual' => 'Manual', 'automatic' => 'Automatic'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= ($selectedTransmission === $value) ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="min_price"><i class="fas fa-money-bill-wave"></i> Min Price</label>
                <input type="number" name="min_price" id="min_price"
                       placeholder="R 0" value="<?= safeOutput($minPrice) ?>"
                       step="1000" min="0">
            </div>
            <div class="form-group">
                <label for="max_price"><i class="fas fa-money-bill-wave"></i> Max Price</label>
                <input type="number" name="max_price" id="max_price"
                       placeholder="R 500,000" value="<?= safeOutput($maxPrice) ?>"
                       step="1000" min="0">
            </div>
            <button type="submit" class="btn btn-search">
                <i class="fas fa-search"></i> Search
            </button>
        </div>

        <div class="sort-group">
            <label for="sort_by"><i class="fas fa-sort"></i> Sort By:</label>
            <select name="sort_by" id="sort_by" onchange="document.getElementById('searchForm').submit()">
                <?php foreach ($sortOptions as $value => $label): ?>
                    <option value="<?= htmlspecialchars($value) ?>" <?= ($sortBy === $value) ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </form>

    <?php if ($hasActiveFilters): ?>
    <div class="filter-tags">
        <span style="color: #666; font-weight: 600; display: flex; align-items: center; gap: 5px;">
            <i class="fas fa-filter"></i> Active Filters:
        </span>
        <?php if ($selectedMake):
            $currentMakeName = '';
            foreach ($makes as $makeOption) {
                if ($makeOption['id'] == $selectedMake) {
                    $currentMakeName = $makeOption['name'];
                    break;
                }
            }
        ?>
            <div class="filter-tag">
                <i class="fas fa-industry"></i>
                Make: <?= safeOutput($currentMakeName) ?>
                <button type="button" onclick="removeFilter('make')" title="Remove filter">×</button>
            </div>
        <?php endif; ?>
        <?php if ($search): ?>
            <div class="filter-tag">
                <i class="fas fa-search"></i>
                "<?= safeOutput($search) ?>"
                <button type="button" onclick="removeFilter('search')" title="Remove filter">×</button>
            </div>
        <?php endif; ?>
        <?php if ($selectedYear !== ''): ?>
            <div class="filter-tag">
                <i class="fas fa-calendar"></i>
                Year: <?= safeOutput($selectedYear) ?>
                <button type="button" onclick="removeFilter('year')" title="Remove filter">×</button>
            </div>
        <?php endif; ?>
        <?php if ($selectedFuelType !== ''): ?>
            <div class="filter-tag">
                <i class="fas fa-gas-pump"></i>
                Fuel: <?= safeOutput(ucfirst($selectedFuelType)) ?>
                <button type="button" onclick="removeFilter('fuel_type')" title="Remove filter">×</button>
            </div>
        <?php endif; ?>
        <?php if ($selectedTransmission !== ''): ?>
            <div class="filter-tag">
                <i class="fas fa-cogs"></i>
                <?= safeOutput(ucfirst($selectedTransmission)) ?>
                <button type="button" onclick="removeFilter('transmission')" title="Remove filter">×</button>
            </div>
        <?php endif; ?>
        <?php if ($minPrice !== ''): ?>
            <div class="filter-tag">
                <i class="fas fa-arrow-up"></i>
                Min: R<?= number_format($minPrice) ?>
                <button type="button" onclick="removeFilter('min_price')" title="Remove filter">×</button>
            </div>
        <?php endif; ?>
        <?php if ($maxPrice !== ''): ?>
            <div class="filter-tag">
                <i class="fas fa-arrow-down"></i>
                Max: R<?= number_format($maxPrice) ?>
                <button type="button" onclick="removeFilter('max_price')" title="Remove filter">×</button>
            </div>
        <?php endif; ?>
        <a href="<?= htmlspecialchars($searchFormAction) ?>" class="filter-tag clear-all">
            <i class="fas fa-times"></i> Clear All Filters
        </a>
    </div>
    <?php endif; ?>
</div>


<script>
(function () {
    const input = document.getElementById('search-text');
    const box = document.getElementById('search-suggestions');
    if (!input || !box) return;

    let debounceTimer = null;
    let activeIndex = -1;
    let items = [];

    function hideBox() {
        box.hidden = true;
        box.innerHTML = '';
        activeIndex = -1;
        items = [];
    }

    function renderSuggestions(results) {
        if (!results.length) {
            box.innerHTML = '<div class="search-suggestions-empty">No matching vehicles found.</div>';
            box.hidden = false;
            items = [];
            return;
        }

        box.innerHTML = results.map((r) => `
            <div class="search-suggestion-item" data-id="${r.id}" data-label="${r.label.replace(/"/g, '&quot;')}">
                <img src="${r.image}" alt="" onerror="this.onerror=null;this.src='no-image.svg';">
                <div>
                    <div class="sugg-name">${r.label}</div>
                    <div class="sugg-meta">R${Number(r.start_price).toLocaleString()}</div>
                </div>
                ${r.status === 'upcoming' ? '<span class="sugg-badge upcoming">Upcoming</span>' : ''}
            </div>
        `).join('');

        items = Array.from(box.querySelectorAll('.search-suggestion-item'));
        items.forEach((el) => {
            el.addEventListener('click', () => {
                window.location.href = `auction.php?id=${el.dataset.id}`;
            });
        });
        box.hidden = false;
    }

    function fetchSuggestions(q) {
        fetch(`api/search_suggestions.php?q=${encodeURIComponent(q)}`)
            .then((res) => res.json())
            .then(renderSuggestions)
            .catch(() => hideBox());
    }

    input.addEventListener('input', () => {
        const q = input.value.trim();
        clearTimeout(debounceTimer);
        activeIndex = -1;

        if (q.length < 2) {
            hideBox();
            return;
        }

        debounceTimer = setTimeout(() => fetchSuggestions(q), 300);
    });

    input.addEventListener('keydown', (e) => {
        if (box.hidden || !items.length) return;

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            activeIndex = Math.min(activeIndex + 1, items.length - 1);
            items.forEach((el, i) => el.classList.toggle('active', i === activeIndex));
            items[activeIndex].scrollIntoView({ block: 'nearest' });
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            activeIndex = Math.max(activeIndex - 1, 0);
            items.forEach((el, i) => el.classList.toggle('active', i === activeIndex));
            items[activeIndex].scrollIntoView({ block: 'nearest' });
        } else if (e.key === 'Enter' && activeIndex >= 0) {
            e.preventDefault();
            items[activeIndex].click();
        } else if (e.key === 'Escape') {
            hideBox();
        }
    });

    document.addEventListener('click', (e) => {
        if (!box.contains(e.target) && e.target !== input) {
            hideBox();
        }
    });
})();
</script>
