/**
 * Register the app-shell worker and reveal a device-aware install action.
 *
 * The install banner lives only in the signed-in Student and Teacher portals.
 * Android and desktop Chromium expose `beforeinstallprompt`, so a tap opens the
 * browser's own install dialog. iOS has no install API and each iOS browser has
 * its own Add to Home Screen menu, so the banner changes to that label and
 * opens the instructions for Safari, Chrome or another iOS browser. A dismissal
 * is remembered on the device for a while so the banner cannot nag. Worker
 * updates stay silent; there is no reload banner. Every part is an enhancement,
 * so unsupported browsers and failed registrations leave the page unchanged.
 */
(function () {
	'use strict';

	var config = window.dznPwa || {};
	var installButtons = Array.prototype.slice.call(document.querySelectorAll('[data-dzn-install-app]'));
	var installSurfaces = Array.prototype.slice.call(document.querySelectorAll('[data-dzn-install-surface]'));
	var dismissButtons = Array.prototype.slice.call(document.querySelectorAll('[data-dzn-install-dismiss]'));
	var helpDialog = document.querySelector('[data-dzn-install-help]');
	var deferredPrompt = null;
	var DISMISS_KEY = 'dzn-pwa-install-dismissed';
	var DISMISS_DAYS = 30;

	/* An existing home-screen install may still start at the marketing home. */
	if (isStandalone() && config.startUrl && isHomeLocation()) {
		window.location.replace(config.startUrl);
		return;
	}

	/* Keep the installed app signed in; the web form stays opt-in. */
	defaultStandaloneSession();

	function defaultStandaloneSession() {
		if (!isStandalone()) {
			return;
		}
		var remember = document.querySelector('input[name="rememberme"]');
		if (remember) {
			remember.checked = true;
		}
	}

	function isHomeLocation() {
		var scope = config.scope || '/';
		if (scope.charAt(scope.length - 1) !== '/') {
			scope += '/';
		}
		return window.location.pathname === scope || window.location.pathname === scope + 'index.php';
	}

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

	function isAndroid() {
		return /Android/i.test(window.navigator.userAgent || '');
	}

	function deviceKind() {
		if (isIos()) {
			var userAgent = window.navigator.userAgent || '';
			if (/CriOS/i.test(userAgent)) {
				return 'ios-chrome';
			}
			if (/FxiOS|EdgiOS|OPiOS/i.test(userAgent)) {
				return 'ios-other';
			}
			return 'ios-safari';
		}
		if (isAndroid()) {
			return 'android';
		}
		return 'desktop';
	}

	function installLabel() {
		if (deviceKind().indexOf('ios') === 0) {
			return config.iosInstallLabel || 'افزودن به صفحه اصلی';
		}
		return config.installLabel || 'نصب برنامه';
	}

	function setInstallVisible(visible) {
		installSurfaces.forEach(function (surface) {
			surface.hidden = !visible;
		});
		installButtons.forEach(function (button) {
			button.hidden = !visible;
		});
	}

	function installDismissed() {
		try {
			var stored = parseInt(window.localStorage.getItem(DISMISS_KEY) || '0', 10);
			if (!stored) {
				return false;
			}
			return Date.now() - stored < DISMISS_DAYS * 24 * 60 * 60 * 1000;
		} catch (error) {
			/* Storage may be unavailable; treat the banner as not dismissed. */
			return false;
		}
	}

	function dismissInstall() {
		try {
			window.localStorage.setItem(DISMISS_KEY, String(Date.now()));
		} catch (error) {
			/* The banner still closes for this page view without storage. */
		}
		setInstallVisible(false);
	}

	function updateInstallLabels() {
		var label = installLabel();
		installButtons.forEach(function (button) {
			button.setAttribute('aria-label', label);
			var text = button.querySelector('[data-dzn-install-label]');
			if (text) {
				text.textContent = label;
			}
		});
	}

	function showDeviceHelp() {
		if (!helpDialog) {
			return;
		}
		var kind = deviceKind();
		Array.prototype.slice.call(helpDialog.querySelectorAll('[data-dzn-install-device]')).forEach(function (section) {
			section.hidden = section.getAttribute('data-dzn-install-device') !== kind;
		});
	}

	function openHelp() {
		showDeviceHelp();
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
			var promptResult = promptEvent.prompt();
			if (promptResult && typeof promptResult.catch === 'function') {
				promptResult.catch(function () {
					openHelp();
				});
			}
		} catch (error) {
			openHelp();
			return;
		}
		if (promptEvent.userChoice && typeof promptEvent.userChoice.then === 'function') {
			promptEvent.userChoice.then(function () {
				setInstallVisible(false);
				closeHelp();
			}, function () {
				setInstallVisible(false);
			});
			return;
		}
		setInstallVisible(false);
	}

	if (!isStandalone() && installButtons.length > 0) {
		updateInstallLabels();

		window.addEventListener('beforeinstallprompt', function (event) {
			event.preventDefault();
			deferredPrompt = event;
			if (!installDismissed()) {
				setInstallVisible(true);
			}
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
		if (isIos() && !installDismissed()) {
			setInstallVisible(true);
		}
	}

	dismissButtons.forEach(function (button) {
		button.addEventListener('click', dismissInstall);
	});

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

	if ('serviceWorker' in navigator && config.serviceWorkerUrl) {
		window.addEventListener('load', function () {
			navigator.serviceWorker
				.register(config.serviceWorkerUrl, { scope: config.scope || '/' })
				.catch(function () {
					/* The site must work exactly as before when registration fails. */
				});
		});
	}
})();
