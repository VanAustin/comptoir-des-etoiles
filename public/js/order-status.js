// Étapes d'une commande : mêmes libellés et couleurs sur tous les écrans (caisse, cuisine,
// Arrivées, Carnet de bord, En direct). Même texte que OrderStatus::label() côté serveur.
// Toujours une couleur (classe st-…) et un libellé écrit.
// Fonctions pures : tests/js/order-status.test.js.

/** Temps d'attente au-delà duquel une commande « À annoncer » ou « Annoncée » est en retard. */
export const LATE_MINUTES = 10;
/** Délai pendant lequel la passe peut remettre en « Annoncée » une commande partie (OrderStatus::RETURN_MINUTES). */
export const RETURN_MINUTES = 15;

const LABELS = { new: "À annoncer", announced: "Annoncée", served: "Remise", cancelled: "Annulée" };

/** Anciennes étapes, pour les commandes existantes : montrées comme les nouvelles. */
const FORMER = { prep: "new", ready: "announced" };

/** Étape affichée : « prep » se montre « À annoncer », « ready » se montre « Annoncée ». */
export function stage(status) {
  return FORMER[status] ?? status;
}

/** Classe de couleur de l'étape (public/css/base.css). */
export function statusClass(status) {
  return `st-${stage(status)}`;
}

/** Heure courte : « 20 h 14 », à l'heure locale de l'appareil. */
export function shortTime(date) {
  const d = date instanceof Date ? date : new Date(date);
  return `${d.getHours()} h ${String(d.getMinutes()).padStart(2, "0")}`;
}

function hasTable(order) {
  return order.tableNumber !== null && order.tableNumber !== undefined;
}

/**
 * Libellé de l'étape. Commande à table servie : « Partie · table 304 · 20 h 14 »
 * (heure du dernier changement d'état) ; servie au comptoir : « Remise ».
 */
export function statusLabel(order) {
  const current = stage(order.status);
  if (current === "served" && hasTable(order)) {
    return `Partie · table ${order.tableNumber} · ${shortTime(order.updatedAt)}`;
  }
  return LABELS[current] ?? current;
}

/** Bouton de la passe pour une commande annoncée : « Partie » à table, « Remise au client » au comptoir. */
export function handOverAction(order) {
  return hasTable(order) ? "Partie" : "Remise au client";
}

/** Minutes écoulées depuis une date, sur l'heure du serveur (now = Date.now() + écart d'horloge). */
export function minutesSince(date, now) {
  return Math.max(0, Math.floor((now - new Date(date).getTime()) / 60000));
}

/** La commande attend encore : « À annoncer » ou « Annoncée ». */
export function isWaiting(order) {
  const current = stage(order.status);
  return current === "new" || current === "announced";
}

/** En retard : attend encore, 10 minutes ou plus après la commande. */
export function isLate(order, now) {
  return isWaiting(order) && minutesSince(order.createdAt, now) >= LATE_MINUTES;
}

/** Partie depuis moins de 15 minutes : le bouton « Revenu à la passe » reste proposé. */
export function canReturnToPass(order, now) {
  return order.status === "served" && now - new Date(order.updatedAt).getTime() < RETURN_MINUTES * 60000;
}
