// Page « En direct » et vue de la caisse : classement, recherche et résumé des commandes.
// Lecture seule. Fonctions pures : tests/js/live-rules.test.js.

import { stage } from "./order-status.js";

/** En cours d'abord (la plus ancienne en tête), puis les terminées (la plus récente en tête). */
export function sortLive(orders) {
  const open = orders.filter((o) => isOpen(o)).sort((a, b) => a.createdAt.localeCompare(b.createdAt));
  const done = orders.filter((o) => !isOpen(o)).sort((a, b) => b.updatedAt.localeCompare(a.updatedAt));
  return [...open, ...done];
}

/** « En cuisine » ou « Prête » : la commande attend encore. */
export function isOpen(order) {
  const current = stage(order.status);
  return current === "new" || current === "ready";
}

/** Recherche par numéro de commande (A12, a12, 12) ou de table (304). */
export function matchesSearch(order, search) {
  const wanted = String(search ?? "").toUpperCase().replace(/\s/g, "");
  if (!wanted) {
    return true;
  }
  return order.displayNumber.toUpperCase().includes(wanted)
    || (order.tableNumber !== null && order.tableNumber !== undefined && String(order.tableNumber) === wanted);
}

/** Nombre de commandes par étape : {new, ready, served, cancelled}. */
export function countByStage(orders) {
  const counts = { new: 0, ready: 0, served: 0, cancelled: 0 };
  for (const order of orders) {
    counts[stage(order.status)] = (counts[stage(order.status)] ?? 0) + 1;
  }
  return counts;
}

/**
 * Temps affiché : attente depuis la commande, ou durée totale pour une commande terminée
 * (« partie en 12 min » à table, « remise en 12 min » au comptoir, « annulée après 3 min »).
 */
export function waitText(order, now) {
  const end = isOpen(order) ? now : new Date(order.updatedAt).getTime();
  const minutes = Math.max(0, Math.floor((end - new Date(order.createdAt).getTime()) / 60000));
  if (isOpen(order)) {
    return `${minutes} min`;
  }
  if (stage(order.status) === "cancelled") {
    return `annulée après ${minutes} min`;
  }
  const atTable = order.tableNumber !== null && order.tableNumber !== undefined;
  return `${atTable ? "partie" : "remise"} en ${minutes} min`;
}

/** En-tête de la caisse : « Mes commandes · 2 en cours » (commandes de cette caisse en cuisine ou prêtes). */
export function summaryLabel(mine) {
  return `Mes commandes · ${mine.filter((o) => isOpen(o)).length} en cours`;
}
