/**
 * Register the app-shell worker, offer a reload when a new shell has installed,
 * and reveal an install affordance when the browser can install the site.
 *
 * Every part is an enhancement: unsupported browsers and failed registrations
 * leave the ordinary page exactly as it was.
 */
(function () {
	'use strict';

	var config = window.dznPwa || {};
	var installButtons = Array.prototype.slice.call(document.querySelectorAll('[data-dzn-install-app]'));
	var helpDialog = document.querySelector('[data-dzn-install-help]');
	var deferredPrompt = null;
	var updateOffered = false;
	var reloading = false;

	function isStandalone() {
		if (window.navigator.standalone === true) {
			return true;
		}
		return !!(window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
	}

	function isIos() {
		var userAgent = window.navigator.userAgent || '';
		return /iPad|iPhone|iPod/.test(userAgent)
			|| (window.navigator.platform === 'MacIntel' && window.navigator.maxTouchPoints > 1);
	}

	function setInstallVisible(visible) {
		installButtons.forEach(function (button) {
			button.hidden = !visible;
		});
	}

	function openHelp() {
		if (!helpDialog) {
			return;
		}
		if (typeof helpDialog.showModal === 'function') {
			if (!helpDialog.open) {
				helpDialog.showModal();
			}
			return;
		}
		helpDialog.setAttribute('open', '');
	}

	function closeHelp() {
		if (!helpDialog) {
			return;
		}
		if (typeof helpDialog.close === 'function' && helpDialog.open) {
			helpDialog.close();
			return;
		}
		helpDialog.removeAttribute('open');
	}

	function requestInstall() {
		if (!deferredPrompt) {
			openHelp();
			return;
		}
		var promptEvent = deferredPrompt;
		deferredPrompt = null;
		try {
			promptEvent.prompt();
		} catch (error) {
			openHelp();
			return;
		}
		if (promptEvent.userChoice && typeof promptEvent.userChoice.then === 'function') {
			promptEvent.userChoice.then(function (choice) {
				if (choice && choice.outcome === 'accepted') {
					setInstallVisible(false);
					closeHelp();
				}
			}, function () {
				/* A failed choice leaves the install button available. */
			});
		}
	}

	if (!isStandalone() && installButtons.length > 0) {
		window.addEventListener('beforeinstallprompt', function (event) {
			event.preventDefault();
			deferredPrompt = event;
			setInstallVisible(true);
		});

		window.addEventListener('appinstalled', function () {
			deferredPrompt = null;
			setInstallVisible(false);
			closeHelp();
		});

		installButtons.forEach(function (button) {
			button.addEventListener('click', requestInstall);
		});

		/* iOS never emits beforeinstallprompt; its install path is the Share menu. */
		if (isIos()) {
			setInstallVisible(true);
		}
	}

	if (helpDialog) {
		Array.prototype.slice.call(helpDialog.querySelectorAll('[data-dzn-install-close]')).forEach(function (button) {
			button.addEventListener('click', closeHelp);
		});
		helpDialog.addEventListener('click', function (event) {
			if (event.target === helpDialog) {
				closeHelp();
			}
		});
	}

	function offerUpdate(registration) {
		if (updateOffered || !navigator.serviceWorker.controller) {
			return;
		}
		updateOffered = true;

		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'dzn-pwa-update';
		button.textContent = config.updateLabel || 'نسخهٔ تازه در دسترس است — بازخوانی';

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

	if ('serviceWorker' in navigator && config.serviceWorkerUrl) {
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
	}
})();
