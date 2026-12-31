// Appuis de la passe : la commande change de colonne tout de suite, l'envoi au serveur suit.
// Fonctions pures, sans navigateur ni réseau, testées par node --test (tests/js/pass-rules.test.js).
//
// Chaque commande a sa file d'appuis pas encore confirmés par le serveur, envoyés un par un, dans
// l'ordre. L'écran montre la réponse du serveur, plus l'effet de ces appuis.

import { handOverAction, stage } from "./order-status.js";

/** Durée du bandeau « Annuler ». Le serveur accepte jusqu'à OrderStatus::UNDO_SECONDS (réseau lent). */
export const UNDO_SECONDS = 5;
/** Deux appuis plus rapprochés sont un double appui : le second toucherait la commande suivante, qui a pris la place. */
export const DOUBLE_TAP_MS = 400;

export function isDoubleTap(nowMs, lastPressMs) {
  return nowMs - lastPressMs < DOUBLE_TAP_MS;
}

/** Prochaine étape d'une commande : « Annoncée », puis « Partie » ou « Remise au client ». */
export function nextStep(order) {
  const url = `/api/orders/${order.uuid}/status`;
  if (stage(order.status) === "announced") {
    return { kind: "served", url, body: { status: "served" }, target: "served", label: handOverAction(order) };
  }
  return { kind: "announced", url, body: { status: "announced" }, target: "announced", label: "Annoncée" };
}

/** Plateau revenu à la passe : la commande partie redevient « Annoncée ». */
export function returnStep(order) {
  return { kind: "return", url: `/api/orders/${order.uuid}/return`, body: undefined, target: "announced", label: "Revenu à la passe" };
}

/** Contraire d'un appui. Un retour à la passe s'annule en faisant repartir la commande. */
export function undoStep(uuid, kind) {
  if (kind === "return") {
    return { kind: "undo", url: `/api/orders/${uuid}/status`, body: { status: "served" }, target: "served" };
  }
  return { kind: "undo", url: `/api/orders/${uuid}/undo`, body: { status: kind }, target: kind === "served" ? "announced" : "new" };
}

/**
 * File d'une commande après « Annuler » sur son dernier appui.
 * Pas encore envoyé : il est retiré. Envoyé, ou essayé sans réponse (le serveur l'a peut-être reçu) :
 * son contraire part après lui ; le serveur ne change rien si l'appui n'était jamais arrivé.
 *
 * @param {Array<{kind: string, state: "waiting"|"sending"|"failed", at: number}>} queue
 */
export function queueAfterUndo(queue, uuid, kind, at) {
  const undo = { ...undoStep(uuid, kind), state: "waiting", at };
  const last = queue.at(-1);
  if (last?.kind === kind && last.state === "waiting") {
    return queue.slice(0, -1);
  }
  if (last?.kind === kind && last.state === "failed") {
    return [...queue.slice(0, -1), undo];
  }
  return [...queue, undo];
}

/**
 * Ce que l'écran montre : listes du serveur, plus l'effet des appuis pas encore confirmés.
 *
 * @param {Map<string, Array<{target: string, at: number}>>} queues file d'appuis par commande
 * @returns {{orders: object[], recent: object[]}} en cours, de la plus ancienne ; parties, de la plus récente
 */
export function project(orders, recent, queues) {
  const all = [...orders, ...recent].map((order) => {
    const last = queues.get(order.uuid)?.at(-1);
    return last && stage(order.status) !== last.target
      ? { ...order, status: last.target, updatedAt: new Date(last.at).toISOString() }
      : order;
  });
  return {
    orders: all.filter((o) => o.status !== "served").sort((a, b) => Date.parse(a.createdAt) - Date.parse(b.createdAt)),
    recent: all.filter((o) => o.status === "served").sort((a, b) => Date.parse(b.updatedAt) - Date.parse(a.updatedAt)),
  };
}

/**
 * Commandes annoncées, réunies par table : le livreur part avec tout. Une commande au comptoir reste
 * seule. L'ordre reçu est gardé, un groupe prenant la place de sa première commande.
 *
 * @returns {object[][]}
 */
export function groupByTable(announced) {
  const groups = new Map();
  for (const order of announced) {
    const key = order.tableNumber ?? order.uuid;
    groups.set(key, [...(groups.get(key) ?? []), order]);
  }
  return [...groups.values()];
}

/**
 * Rang d'une commande parmi celles de sa table qui ne sont pas encore parties : les annoncées d'abord,
 * puis celles à annoncer. 1 sans table.
 */
export function tableRank(order, open) {
  if (order.tableNumber == null) {
    return 1;
  }
  const sameTable = open.filter((o) => o.tableNumber === order.tableNumber);
  const announced = sameTable.filter((o) => stage(o.status) === "announced");
  const others = sameTable.filter((o) => stage(o.status) !== "announced");
  return [...announced, ...others].findIndex((o) => o.uuid === order.uuid) + 1;
}

/** « + 2e commande · table 304 », ou null pour la première commande de la table. */
export function extraOrderLabel(rank, tableNumber) {
  return rank > 1 ? `+ ${rank}e commande · table ${tableNumber}` : null;
}

/** Articles d'une commande sur une ligne : « 1 × Formule Duo (2 × Crêpe), 2 × Frites ». */
export function linesSummary(lines) {
  return lines
    .map((line) => {
      const components = (line.components ?? []).map((c) => `${c.quantity} × ${c.label}`).join(", ");
      return `${line.quantity} × ${line.label}${components ? ` (${components})` : ""}`;
    })
    .join(", ");
}

/** Échec provisoire : gardé et renvoyé tout seul. Sinon, refus du serveur : l'écran reprend son état à lui. */
export function isTemporary(status) {
  return status === 0 || status === 429 || status >= 500;
}

/** Contenu demandé avant la fin d'un envoi : peut-être déjà dépassé, à redemander. */
export function isStale(pollStartedAt, lastSettledAt) {
  return pollStartedAt <= lastSettledAt;
}
