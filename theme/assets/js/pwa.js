/**
 * Register the app-shell service worker and offer a reload when a new shell
 * has installed. Registration is an enhancement: any failure is ignored so the
 * ordinary page never depends on it.
 */
(function () {
	'use strict';

	if (!('serviceWorker' in navigator)) {
		return;
	}

	var config = window.dznPwa || {};
	if (!config.serviceWorkerUrl) {
		return;
	}

	var prompted = false;
	var reloading = false;

	function offerUpdate(registration) {
		if (prompted || !navigator.serviceWorker.controller) {
			return;
		}
		prompted = true;

		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'dzn-pwa-update';
		button.textContent = config.updateLabel || 'نسخهٔ تازه در دسترس است — بازخوانی';
		button.style.cssText = 'position:fixed;bottom:16px;left:50%;transform:translateX(-50%);z-index:9999;padding:10px 18px;border:0;border-radius:999px;background:#104A4D;color:#FBF8F2;font:inherit;box-shadow:0 8px 24px rgba(0,0,0,.28);cursor:pointer;';

		navigator.serviceWorker.addEventListener('controllerchange', function () {
			if (reloading) {
				return;
			}
			reloading = true;
			window.location.reload();
		});

		button.addEventListener('click', function () {
			button.disabled = true;
			if (registration.waiting) {
				registration.waiting.postMessage({ type: 'SKIP_WAITING' });
				return;
			}
			window.location.reload();
		});

		document.body.appendChild(button);
	}

	window.addEventListener('load', function () {
		navigator.serviceWorker
			.register(config.serviceWorkerUrl, { scope: config.scope || '/' })
			.then(function (registration) {
				if (registration.waiting) {
					offerUpdate(registration);
				}
				registration.addEventListener('updatefound', function () {
					var installing = registration.installing;
					if (!installing) {
						return;
					}
					installing.addEventListener('statechange', function () {
						if (installing.state === 'installed') {
							offerUpdate(registration);
						}
					});
				});
			})
			.catch(function () {
				/* The site must work exactly as before when registration fails. */
			});
	});
})();
