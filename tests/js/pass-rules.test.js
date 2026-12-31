// Appuis de la passe : effet immédiat, annulation, reprise après une coupure.
// Lancé par : docker compose run --rm jstest

import { test } from "node:test";
import assert from "node:assert/strict";

import { extraOrderLabel, groupByTable, isDoubleTap, isStale, isTemporary, linesSummary, nextStep, project, queueAfterUndo, returnStep, tableRank, undoStep } from "../../public/js/pass-rules.js";

const at = Date.parse("2027-02-27T19:00:00Z");
const order = (uuid, status, minutes, extra = {}) => ({
  uuid, status, tableNumber: null,
  createdAt: new Date(at - minutes * 60000).toISOString(),
  updatedAt: new Date(at - minutes * 60000).toISOString(),
  ...extra,
});
const entry = (step, state = "waiting") => ({ ...step, state, at });
const ids = (list) => list.map((o) => o.uuid);

test("étapes : Annoncée, puis Partie ou Remise au client, anciennes étapes comprises", () => {
  assert.equal(nextStep(order("a", "new", 1)).target, "announced");
  assert.equal(nextStep(order("a", "prep", 1)).target, "announced");
  assert.equal(nextStep(order("a", "announced", 1)).label, "Remise au client");
  assert.equal(nextStep(order("a", "ready", 1, { tableNumber: 304 })).label, "Partie");
  assert.equal(nextStep(order("a", "ready", 1)).target, "served");
});

test("un appui change la commande de colonne tout de suite", () => {
  const orders = [order("a", "new", 5), order("b", "announced", 9)];
  const queues = new Map([["a", [entry(nextStep(orders[0]))]], ["b", [entry(nextStep(orders[1]))]]]);
  const shown = project(orders, [order("c", "served", 2)], queues);

  assert.deepEqual(shown.orders.map((o) => [o.uuid, o.status]), [["a", "announced"]]);
  assert.deepEqual(ids(shown.recent), ["b", "c"], "la dernière partie en premier");
  assert.equal(orders[0].status, "new", "la réponse du serveur n'est pas modifiée");
});

test("sans appui en attente, l'écran montre le serveur, de la plus ancienne à la plus récente", () => {
  const shown = project([order("a", "new", 1), order("b", "prep", 9)], [], new Map());
  assert.deepEqual(ids(shown.orders), ["b", "a"]);
});

test("Annuler : l'étape d'avant est demandée", () => {
  assert.deepEqual(undoStep("a", "announced"), { kind: "undo", url: "/api/orders/a/undo", body: { status: "announced" }, target: "new" });
  assert.equal(undoStep("a", "served").target, "announced");
  assert.deepEqual(undoStep("a", "return").body, { status: "served" }, "le plateau repart");
});

test("Annuler un appui pas encore envoyé : il est retiré, rien ne part", () => {
  const first = entry(nextStep(order("a", "new", 1)), "failed");
  const second = entry(nextStep(order("a", "announced", 1)));
  assert.deepEqual(queueAfterUndo([first, second], "a", "served", at), [first]);
});

test("Annuler un appui en cours d'envoi ou déjà confirmé : son contraire part après lui", () => {
  const sending = entry(nextStep(order("a", "new", 1)), "sending");
  assert.deepEqual(queueAfterUndo([sending], "a", "announced", at).map((e) => e.kind), ["announced", "undo"]);
  assert.deepEqual(queueAfterUndo([], "a", "announced", at).map((e) => e.kind), ["undo"]);
});

test("Annuler un appui resté sans réponse : le serveur l'a peut-être reçu, son contraire le remplace", () => {
  const failed = entry(returnStep(order("a", "served", 1)), "failed");
  assert.deepEqual(queueAfterUndo([failed], "a", "return", at).map((e) => [e.kind, e.target]), [["undo", "served"]]);
});

test("après Annuler, la commande reprend sa colonne, même si le serveur n'a pas encore répondu", () => {
  const server = [order("a", "announced", 5)];
  const shown = project(server, [], new Map([["a", queueAfterUndo([], "a", "announced", at)]]));
  assert.equal(shown.orders[0].status, "new");
});

test("commandes annoncées d'une même table réunies, à la place de la première ; comptoir à part", () => {
  const list = [
    order("a", "announced", 9, { tableNumber: 304 }),
    order("b", "announced", 7),
    order("c", "ready", 5, { tableNumber: 304 }),
    order("d", "announced", 4),
    order("e", "announced", 3, { tableNumber: 512 }),
  ];
  assert.deepEqual(groupByTable(list).map(ids), [["a", "c"], ["b"], ["d"], ["e"]]);
  assert.deepEqual(groupByTable([]), []);
});

test("2e commande d'une table : signalée tant que la première n'est pas partie", () => {
  const first = order("a", "new", 9, { tableNumber: 304 });
  const second = order("b", "new", 2, { tableNumber: 304 });
  const other = order("c", "new", 5, { tableNumber: 512 });
  assert.deepEqual([first, second, other].map((o) => tableRank(o, [first, other, second])), [1, 2, 1]);
  assert.equal(tableRank(second, [other, second]), 1, "la première est partie");
  assert.equal(tableRank(order("d", "new", 1), [first, second]), 1, "au comptoir");
});

test("2e commande annoncée avant la première : c'est la première qui s'ajoute", () => {
  const first = order("a", "new", 9, { tableNumber: 304 });
  const second = order("b", "announced", 2, { tableNumber: 304 });
  assert.equal(tableRank(first, [first, second]), 2);
  assert.equal(tableRank(second, [first, second]), 1);
});

test("mention « + 2e commande »", () => {
  assert.equal(extraOrderLabel(1, 304), null);
  assert.equal(extraOrderLabel(2, 304), "+ 2e commande · table 304");
  assert.equal(extraOrderLabel(3, 304), "+ 3e commande · table 304");
});

test("double appui ignoré", () => {
  assert.equal(isDoubleTap(1200, 1000), true);
  assert.equal(isDoubleTap(1400, 1000), false);
  assert.equal(isDoubleTap(0, -Infinity), false);
});

test("réseau, serveur en panne ou trop de requêtes : on renvoie ; refus : l'état du serveur fait foi", () => {
  assert.deepEqual([0, 429, 500, 503].map(isTemporary), [true, true, true, true]);
  assert.deepEqual([400, 404, 409].map(isTemporary), [false, false, false]);
});

test("une lecture commencée avant la fin d'un envoi est écartée", () => {
  assert.equal(isStale(1000, 1500), true);
  assert.equal(isStale(1500, 1500), true);
  assert.equal(isStale(1501, 1500), false);
  assert.equal(isStale(0, -Infinity), false);
});

test("articles sur une ligne, composition des formules comprise", () => {
  assert.equal(linesSummary([
    { label: "Formule Duo", quantity: 1, components: [{ label: "Crêpe", quantity: 2 }, { label: "Cidre", quantity: 1 }] },
    { label: "Frites", quantity: 2, components: [] },
  ]), "1 × Formule Duo (2 × Crêpe, 1 × Cidre), 2 × Frites");
  // Articles du comptoir : envoyés sans composition
  assert.equal(linesSummary([{ label: "Café", quantity: 3 }]), "3 × Café");
  assert.equal(linesSummary([]), "");
});
