// « À remettre au comptoir » : ce que cette caisse doit encore donner, en fonctions pures, sans
// navigateur ni réseau (tests/js/handover-rules.test.js). till-handover.js les applique.
//
// État : { orders, given }
//   orders : commandes à remettre, de la plus ancienne à la plus récente. `local` : encaissée ici,
//            pas encore vue dans une réponse du serveur ;
//   given  : appuis « Donné », par UUID : { at, sent }. Gardés tant que le serveur peut encore
//            renvoyer la commande (réponse partie avant l'appui).

/** « Annuler » reste proposé ce temps-là ; l'appui n'est envoyé qu'après. */
export const UNDO_MS = 5000;
/** Comme le serveur : les dernières commandes seulement. */
export const MAX_ORDERS = 20;

export const emptyState = () => ({ orders: [], given: {} });

const byAge = (a, b) => Date.parse(a.createdAt) - Date.parse(b.createdAt);

/** Commande encaissée à l'instant, en ligne ou non. Rien à remettre : rien à afficher. */
export function addOrder(state, order) {
  if (order.lines.length === 0 || state.orders.some((o) => o.uuid === order.uuid)) {
    return state;
  }
  return { ...state, orders: [...state.orders, { ...order, local: true }].slice(-MAX_ORDERS) };
}

/**
 * Réponse du serveur, qui fait référence.
 * @param {object[]} toHandOver commandes à remettre selon le serveur
 * @param {string[]} known numéros de toutes les commandes de cette caisse connues du serveur
 */
export function receive(state, toHandOver, known) {
  const listed = new Set(toHandOver.map((o) => o.uuid));
  const arrived = new Set(known);
  // Encaissée hors ligne, ou juste après le départ de cette réponse : gardée
  const local = state.orders.filter((o) => o.local && !listed.has(o.uuid) && !arrived.has(o.displayNumber));
  const orders = [...toHandOver.map((o) => ({ ...o, local: false })), ...local].sort(byAge).slice(-MAX_ORDERS);
  const given = Object.fromEntries(Object.entries(state.given).filter(([uuid, { sent }]) => !sent || orders.some((o) => o.uuid === uuid)));
  return { orders, given };
}

export function give(state, uuid, now) {
  return state.given[uuid] ? state : { ...state, given: { ...state.given, [uuid]: { at: now, sent: false } } };
}

/** « Annuler », dans les 5 secondes : l'appui n'est pas encore parti. */
export function undo(state, uuid, now) {
  if (!canUndo(state, uuid, now)) {
    return state;
  }
  const { [uuid]: _, ...given } = state.given;
  return { ...state, given };
}

export function canUndo(state, uuid, now) {
  const mark = state.given[uuid];
  return Boolean(mark) && !mark.sent && now - mark.at < UNDO_MS;
}

/** Commandes affichées ; « Donné » à l'instant : encore là, avec « Annuler ». */
export function visible(state, now) {
  return state.orders
    .filter((o) => !state.given[o.uuid] || canUndo(state, o.uuid, now))
    .map((o) => ({ ...o, given: Boolean(state.given[o.uuid]) }));
}

/** Nombre annoncé par « À remettre (3) » : sans celles qu'on vient de donner. */
export function countToHandOver(state) {
  return state.orders.filter((o) => !state.given[o.uuid]).length;
}

/** Appuis à envoyer maintenant. isQueued : commande encore dans la file d'attente, inconnue du serveur. */
export function toSend(state, now, isQueued) {
  return Object.entries(state.given)
    .filter(([uuid, { at, sent }]) => !sent && now - at >= UNDO_MS && !isQueued(uuid))
    .map(([uuid]) => uuid);
}

/**
 * Après un envoi. Sans réponse utile : gardé, renvoyé plus tard. Accepté, ou refusé pour de bon
 * (commande annulée, inconnue) : rien d'autre à envoyer.
 * @param {number} status 200 si accepté, 0 sans réponse
 */
export function afterSend(state, uuid, status) {
  if (!status || status >= 500 || status === 429 || status === 401 || !state.given[uuid]) {
    return state;
  }
  return { ...state, given: { ...state.given, [uuid]: { ...state.given[uuid], sent: true } } };
}
