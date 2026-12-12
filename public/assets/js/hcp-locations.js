'use strict';

(() => {
    const dataElement = document.getElementById('hcp-location-data');
    if (!dataElement) {
        return;
    }

    let locationData;
    try {
        locationData = JSON.parse(dataElement.textContent).states;
    } catch (error) {
        console.error('The local State and LGA dataset could not be loaded.', error);
        return;
    }

    const lgasByState = new Map(
        locationData.map((entry) => [entry.name, entry.lgas])
    );

    document.querySelectorAll('[data-state-select]').forEach((stateSelect) => {
        const lgaSelect = stateSelect.form?.querySelector('[data-lga-select]');
        if (!lgaSelect) {
            return;
        }

        const populateLgas = (selectedLga = '') => {
            const lgas = lgasByState.get(stateSelect.value) || [];
            lgaSelect.replaceChildren(new Option('Select LGA', ''));
            lgas.forEach((lga) => {
                lgaSelect.add(new Option(lga, lga));
            });
            lgaSelect.value = lgas.includes(selectedLga) ? selectedLga : '';
            lgaSelect.disabled = lgas.length === 0;
        };

        stateSelect.addEventListener('change', () => populateLgas());
        populateLgas(lgaSelect.dataset.selectedLga || '');
    });
})();
