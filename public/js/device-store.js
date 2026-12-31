// Jumelage de la tablette (jeton et description) et numérotation de la caisse, rangés dans IndexedDB.
// Le jeton n'est jamais mis dans une URL, ni dans le stockage local du navigateur.

const DB_NAME = "comptoir-des-etoiles";
const DB_VERSION = 2;
const STORE = "device";
/** Commandes encaissées sans réseau, en attente d'envoi (clé : UUID de la commande). */
const OUTBOX = "outbox";
const KEY = "current";
const NUMBERING_KEY = "numbering";
const MENU_KEY = "menu";
/** Colonne « À remettre au comptoir » : commandes affichées et appuis « Donné » pas encore envoyés. */
const HANDOVER_KEY = "handover";

function openDatabase() {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open(DB_NAME, DB_VERSION);
    request.onupgradeneeded = () => {
      const db = request.result;
      if (!db.objectStoreNames.contains(STORE)) {
        db.createObjectStore(STORE);
      }
      if (!db.objectStoreNames.contains(OUTBOX)) {
        db.createObjectStore(OUTBOX, { keyPath: "uuid" });
      }
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
}

async function withStore(mode, action, storeName = STORE) {
  const db = await openDatabase();
  try {
    return await new Promise((resolve, reject) => {
      const transaction = db.transaction(storeName, mode);
      const request = action(transaction.objectStore(storeName));
      transaction.oncomplete = () => resolve(request.result);
      transaction.onerror = () => reject(transaction.error);
      transaction.onabort = () => reject(transaction.error);
    });
  } finally {
    db.close();
  }
}

/**
 * refused : message du dernier refus du serveur (tablette retirée, jumelage expiré…).
 * @returns {Promise<{token: string, expiresAt: string, device: object, refused?: string} | null>}
 */
export async function getPairing() {
  return (await withStore("readonly", (store) => store.get(KEY))) ?? null;
}

export function savePairing(pairing) {
  return withStore("readwrite", (store) => store.put(pairing, KEY));
}

/**
 * Le serveur refuse ce jumelage. Le jeton est gardé jusqu'à un nouveau jumelage réussi : si un
 * autre événement a été activé par erreur, la tablette refonctionne dès que le bon est réactivé.
 */
export async function markRefused(message) {
  const pairing = await getPairing();
  if (pairing) {
    await savePairing({ ...pairing, refused: message });
  }
}

/** Description à jour de la tablette (/api/me), dont event.active : ouverte, ou en attente. */
export async function saveDevice(device) {
  const pairing = await getPairing();
  if (pairing) {
    await savePairing({ ...pairing, device });
  }
}

/** Événement pas actif : la tablette reste jumelée et s'ouvre sur l'écran d'attente. */
export async function markEventClosed() {
  const pairing = await getPairing();
  if (pairing?.device) {
    await saveDevice({ ...pairing.device, event: { ...pairing.device.event, active: false } });
  }
}

/** Oublie le jumelage. Les commandes en attente d'envoi, elles, ne sont jamais effacées ici. */
export function clearPairing() {
  return withStore("readwrite", (store) => {
    store.delete(NUMBERING_KEY);
    store.delete(MENU_KEY);
    store.delete(HANDOVER_KEY);
    return store.delete(KEY);
  });
}

/**
 * Remplace le jumelage par un autre, en une seule transaction : numérotation et menu de
 * l'ancien poste sont oubliés, sans moment où la tablette ne serait plus jumelée.
 * Les commandes en attente d'envoi ne sont jamais effacées ici.
 */
export function replacePairing(pairing) {
  return withStore("readwrite", (store) => {
    store.delete(NUMBERING_KEY);
    store.delete(MENU_KEY);
    store.delete(HANDOVER_KEY);
    return store.put(pairing, KEY);
  });
}

/**
 * Prochain numéro de commande de la caisse. Il n'est valable que pour la même
 * lettre et le même événement : la numérotation repart à 1 à chaque événement.
 *
 * @returns {Promise<{scope: string, next: number} | null>}
 */
export async function getNumbering() {
  return (await withStore("readonly", (store) => store.get(NUMBERING_KEY))) ?? null;
}

export function saveNumbering(numbering) {
  return withStore("readwrite", (store) => store.put(numbering, NUMBERING_KEY));
}

/** Réglage propre à la tablette (son activé…), gardé d'une ouverture à l'autre. */
export async function getPreference(name, fallback) {
  return (await withStore("readonly", (store) => store.get(`pref:${name}`))) ?? fallback;
}

export function savePreference(name, value) {
  return withStore("readwrite", (store) => store.put(value, `pref:${name}`));
}

/** Dernier menu reçu, pour ouvrir la caisse sans réseau. */
export async function getMenuCache() {
  return (await withStore("readonly", (store) => store.get(MENU_KEY))) ?? null;
}

export function saveMenuCache(menu) {
  return withStore("readwrite", (store) => store.put(menu, MENU_KEY));
}

/** Colonne « À remettre au comptoir », retrouvée après un rechargement, même sans réseau. */
export async function getHandover() {
  return (await withStore("readonly", (store) => store.get(HANDOVER_KEY))) ?? null;
}

export function saveHandover(handover) {
  return withStore("readwrite", (store) => store.put(handover, HANDOVER_KEY));
}

/** @returns {Promise<object[]>} commandes en attente, de la plus ancienne à la plus récente */
export async function getOutbox() {
  const entries = (await withStore("readonly", (store) => store.getAll(), OUTBOX)) ?? [];
  return entries.sort((a, b) => a.savedAt.localeCompare(b.savedAt));
}

export function saveOutboxEntry(entry) {
  return withStore("readwrite", (store) => store.put(entry), OUTBOX);
}

export function deleteOutboxEntry(uuid) {
  return withStore("readwrite", (store) => store.delete(uuid), OUTBOX);
}
