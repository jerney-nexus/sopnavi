(() => {
    'use strict';
    const key = 'sopnavi-theme';
    const themes = ['system', 'light', 'dark'];
    let preference = 'system';
    let storageError = false;

    const reportStorageError = error => {
        if (!(error instanceof DOMException) || !['SecurityError', 'QuotaExceededError'].includes(error.name)) {
            throw error;
        }
        console.warn('SOPNavi: The display preference could not be saved or loaded.', error);
        storageError = true;
    };
    const readPreference = () => {
        try {
            const stored = localStorage.getItem(key);
            if (stored !== null && !themes.includes(stored)) {
                console.warn('SOPNavi: Invalid display preference in local storage.');
            }
            return themes.includes(stored) ? stored : 'system';
        } catch (error) {
            reportStorageError(error);
            return 'system';
        }
    };
    const applyPreference = value => {
        preference = value;
        if (value === 'system') {
            document.documentElement.removeAttribute('data-theme');
        } else {
            document.documentElement.setAttribute('data-theme', value);
        }
    };

    applyPreference(readPreference());
    document.addEventListener('DOMContentLoaded', () => {
        const control = document.querySelector('.theme-control');
        const select = document.querySelector('#theme');
        const message = document.querySelector('.theme-message');
        const updateMessage = () => {
            message.hidden = !storageError;
            message.textContent = storageError
                ? 'Die Darstellung kann in diesem Browser nicht dauerhaft gespeichert werden.'
                : '';
        };
        select.value = preference;
        control.hidden = false;
        updateMessage();
        select.addEventListener('change', () => {
            applyPreference(select.value);
            try {
                localStorage.setItem(key, preference);
                storageError = false;
            } catch (error) {
                reportStorageError(error);
            }
            updateMessage();
        });
        window.addEventListener('storage', event => {
            if (event.key !== key && event.key !== null) return;
            applyPreference(readPreference());
            select.value = preference;
            updateMessage();
        });
    });
})();
