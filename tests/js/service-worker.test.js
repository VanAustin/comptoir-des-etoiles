// Service worker (src/Pwa/service-worker.js) : une caisse rechargée doit toujours pouvoir encaisser.
// Le vrai fichier est exécuté avec un faux réseau et un faux cache, sans navigateur.
// Lancement : docker compose run --rm jstest

import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import vm from "node:vm";

const SOURCE = readFileSync(new URL("../../src/Pwa/service-worker.js", import.meta.url), "utf8");
const ORIGIN = "https://comptoir.test";

/** Charge le service worker ; `network` répond à fetch, `stored` est ce que la tablette a déjà gardé. */
function load({ network, stored = {}, fastTimers = false }) {
  const store = new Map(Object.entries(stored).map(([path, body]) => [path, new Response(body)]));
  const cache = {
    match: async (key) => store.get(key)?.clone(),
    put: async (key, response) => { store.set(key, response); },
  };
  const listeners = {};
  vm.runInNewContext(`const VERSION = "test"; const PRECACHE = ["/", "/demarrer", "/caisse", "/js/till.js"];\n${SOURCE}`, {
    URL, Request, Response, Error, Promise,
    setTimeout: (callback, ms) => setTimeout(callback, fastTimers ? 1 : ms),
    clearTimeout,
    fetch: network,
    caches: { open: async () => cache, match: cache.match },
    self: {
      registration: { scope: `${ORIGIN}/` },
      location: { origin: ORIGIN },
      addEventListener: (type, listener) => { listeners[type] = listener; },
    },
  });

  return {
    /** Réponse du service worker, ou undefined s'il laisse faire le navigateur. */
    open: (path, { mode = "navigate", method = "GET" } = {}) => {
      let answer;
      listeners.fetch({ request: { url: ORIGIN + path, mode, method }, respondWith: (promise) => { answer = promise; } });
      return answer;
    },
    stored: async (path) => store.get(path)?.clone().text(),
  };
}

const answers = (body, status = 200) => async () => new Response(body, { status });

test("serveur en marche : sa page est affichée, et la copie mise à jour", async () => {
  const worker = load({ network: answers("nouvelle"), stored: { "/caisse": "ancienne" } });
  assert.equal(await (await worker.open("/caisse")).text(), "nouvelle");
  assert.equal(await worker.stored("/caisse"), "nouvelle");
});

test("serveur en panne (500 et plus) : la copie de la tablette, jamais remplacée par l'erreur", async () => {
  for (const status of [500, 502, 503, 504]) {
    const worker = load({ network: answers("erreur", status), stored: { "/caisse": "copie" } });
    const response = await worker.open("/caisse");
    assert.equal(response.status, 200, `statut ${status}`);
    assert.equal(await response.text(), "copie", `statut ${status}`);
    assert.equal(await worker.stored("/caisse"), "copie", `statut ${status}`);
  }
});

test("serveur en panne et aucune copie : la page d'erreur du serveur, jamais gardée", async () => {
  const worker = load({ network: answers("erreur", 500) });
  const response = await worker.open("/caisse");
  assert.equal(response.status, 500);
  assert.equal(await worker.stored("/caisse"), undefined);
});

test("page refusée ou introuvable (4xx) : affichée telle quelle, copie intacte", async () => {
  const worker = load({ network: answers("introuvable", 404), stored: { "/caisse": "copie" } });
  assert.equal((await worker.open("/caisse")).status, 404);
  assert.equal(await worker.stored("/caisse"), "copie");
});

test("sans réseau, ou sans réponse à temps : la copie de la tablette", async () => {
  const cut = load({ network: async () => { throw new TypeError("réseau coupé"); }, stored: { "/caisse": "copie" } });
  assert.equal(await (await cut.open("/caisse")).text(), "copie");

  const slow = load({ network: () => new Promise(() => {}), stored: { "/caisse": "copie" }, fastTimers: true });
  assert.equal(await (await slow.open("/caisse")).text(), "copie");
});

test("l'API, l'administration et les envois ne passent jamais par la copie", () => {
  const worker = load({ network: answers("") });
  for (const path of ["/api/menu", "/admin/carnet", "/login", "/sw.js"]) {
    assert.equal(worker.open(path), undefined, path);
  }
  assert.equal(worker.open("/caisse", { method: "POST" }), undefined);
});

test("accueil et /demarrer : la copie tout de suite, sans attendre le réseau", async () => {
  const worker = load({ network: () => new Promise(() => {}), stored: { "/": "entrée", "/demarrer": "entrée" } });
  assert.equal(await (await worker.open("/")).text(), "entrée");
  assert.equal(await (await worker.open("/demarrer")).text(), "entrée");
});
