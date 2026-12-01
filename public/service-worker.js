const SHELL_CACHE = 'gatepass-scanner-shell-v1';
const PHOTO_CACHE = 'gatepass-scanner-photos-v1';
const CAMERA_LIBRARY = 'https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js';
const SCANNER_PATH = '/scanner';
const DATABASE_NAME = 'gatepass-scanner';

self.addEventListener('install', (event) => {
	event.waitUntil((async () => {
		const controller = new AbortController();
		const timeout = setTimeout(() => controller.abort(), 5000);
		try {
			const response = await fetch(new Request(CAMERA_LIBRARY, { mode: 'no-cors', signal: controller.signal }));
			if (response.ok || response.type === 'opaque') {
				const cache = await caches.open(SHELL_CACHE);
				await cache.put(CAMERA_LIBRARY, response);
			}
		} catch (error) {
			console.warn('The camera library could not be cached for offline use.', error);
		} finally {
			clearTimeout(timeout);
		}
		await self.skipWaiting();
	})());
});

self.addEventListener('activate', (event) => {
	event.waitUntil((async () => {
		const cacheNames = await caches.keys();
		await Promise.all(cacheNames
			.filter((name) => name.startsWith('gatepass-scanner-') && ![SHELL_CACHE, PHOTO_CACHE].includes(name))
			.map((name) => caches.delete(name)));
		await self.clients.claim();
	})());
});

self.addEventListener('message', (event) => {
	if (event.data?.type !== 'prime-scanner-shell') return;

	event.waitUntil((async () => {
		const cache = await caches.open(SHELL_CACHE);
		const assets = Array.isArray(event.data.assets) ? event.data.assets : [];
		await Promise.all(assets.map(async (assetUrl) => {
			try {
				const url = new URL(assetUrl, self.location.origin);
				if (url.origin !== self.location.origin || !/^\/(?:build\/assets|local-assets)\/.+\.(?:js|css)$/.test(url.pathname)) return;
				const response = await fetch(url.href, { credentials: 'include' });
				if (response.ok) await cache.put(url.href, response);
			} catch (error) {
				console.warn('A scanner asset could not be cached for offline use.', error);
			}
		}));

		try {
			const response = await fetch(SCANNER_PATH, {
				credentials: 'include',
				headers: { Accept: 'text/html' },
			});
			if (response.ok) await cache.put(SCANNER_PATH, response);
		} catch (error) {
			console.warn('The scanner page could not be cached for offline use.', error);
		}
	})());
});

const clearPrivateScannerData = async () => {
	await Promise.all([caches.delete(SHELL_CACHE), caches.delete(PHOTO_CACHE)]);
	await new Promise((resolve) => {
		const request = indexedDB.open(DATABASE_NAME, 1);
		request.onupgradeneeded = () => {
			const database = request.result;
			if (!database.objectStoreNames.contains('cache')) database.createObjectStore('cache');
			if (!database.objectStoreNames.contains('queue')) database.createObjectStore('queue', { keyPath: 'scanId' });
		};
		request.onsuccess = () => {
			const database = request.result;
			const transaction = database.transaction('cache', 'readwrite');
			transaction.objectStore('cache').clear();
			transaction.oncomplete = () => {
				database.close();
				resolve();
			};
			transaction.onerror = () => {
				database.close();
				console.warn('Offline verification cache could not be cleared.');
				resolve();
			};
		};
		request.onerror = () => {
			console.warn('Offline verification cache could not be cleared.');
			resolve();
		};
	});
};

self.addEventListener('fetch', (event) => {
	const request = event.request;
	const url = new URL(request.url);

	if (request.method === 'POST' && url.origin === self.location.origin && ['/logout', '/api/logout'].includes(url.pathname)) {
		event.respondWith((async () => {
			await clearPrivateScannerData();
			return fetch(request);
		})());
		return;
	}

	if (request.method !== 'GET') return;

	if (url.origin === self.location.origin && request.mode === 'navigate' && url.pathname === SCANNER_PATH) {
		event.respondWith((async () => {
			try {
				const response = await fetch(request);
				if (response.ok) {
					const cache = await caches.open(SHELL_CACHE);
					await cache.put(SCANNER_PATH, response.clone());
				}
				return response;
			} catch {
				return (await caches.match(SCANNER_PATH))
					|| new Response('Scanner is unavailable offline until it has been opened online.', { status: 503 });
			}
		})());
		return;
	}

	if (request.url === CAMERA_LIBRARY) {
		event.respondWith((async () => {
			const cache = await caches.open(SHELL_CACHE);
			const cachedResponse = await cache.match(CAMERA_LIBRARY);
			if (cachedResponse) return cachedResponse;
			const response = await fetch(request);
			if (response.ok || response.type === 'opaque') await cache.put(CAMERA_LIBRARY, response.clone());
			return response;
		})());
		return;
	}

	if (url.origin === self.location.origin && /^\/institutional-members\/\d+\/photo$/.test(url.pathname)) {
		event.respondWith((async () => {
			const cache = await caches.open(PHOTO_CACHE);
			try {
				const response = await fetch(request);
				if (response.ok) await cache.put(request, response.clone());
				return response;
			} catch {
				return (await cache.match(request))
					|| new Response('Photo unavailable offline.', { status: 503 });
			}
		})());
		return;
	}

	if (url.origin === self.location.origin && ['script', 'style'].includes(request.destination)) {
		event.respondWith((async () => {
			const cache = await caches.open(SHELL_CACHE);
			try {
				const response = await fetch(request);
				if (response.ok) await cache.put(request, response.clone());
				return response;
			} catch {
				return (await cache.match(request)) || Response.error();
			}
		})());
	}
});
