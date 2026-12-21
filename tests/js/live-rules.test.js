// Page « En direct » : classement, recherche, résumé.
// Lancé par : docker compose run --rm jstest

import { test } from "node:test";
import assert from "node:assert/strict";

import { countByStage, isOpen, matchesSearch, sortLive, summaryLabel, waitText } from "../../public/js/live-rules.js";

const now = Date.parse("2026-12-18T20:30:00Z");
const ago = (m) => new Date(now - m * 60000).toISOString();
const order = (displayNumber, status, created, updated = created, tableNumber = null) =>
  ({ displayNumber, status, createdAt: ago(created), updatedAt: ago(updated), tableNumber });

test("en cours d'abord, de la plus ancienne ; puis terminées, de la plus récente", () => {
  const orders = [
    order("A3", "served", 30, 20),
    order("A5", "announced", 8, 2),
    order("A1", "new", 12),
    order("A4", "cancelled", 25, 5),
    order("A2", "prep", 10),
  ];
  assert.deepEqual(sortLive(orders).map((o) => o.displayNumber), ["A1", "A2", "A5", "A4", "A3"]);
});

test("commande en cours : À annoncer (y compris l'ancienne étape prep) ou Annoncée", () => {
  assert.equal(isOpen({ status: "new" }), true);
  assert.equal(isOpen({ status: "prep" }), true);
  assert.equal(isOpen({ status: "announced" }), true);
  assert.equal(isOpen({ status: "served" }), false);
  assert.equal(isOpen({ status: "cancelled" }), false);
});

test("recherche par numéro de commande ou de table", () => {
  const atTable = order("B12", "announced", 3, 1, 304);
  assert.equal(matchesSearch(atTable, ""), true);
  assert.equal(matchesSearch(atTable, "b12"), true);
  assert.equal(matchesSearch(atTable, " B 12 "), true);
  assert.equal(matchesSearch(atTable, "12"), true);
  assert.equal(matchesSearch(atTable, "304"), true);
  assert.equal(matchesSearch(atTable, "30"), false, "table : numéro exact");
  assert.equal(matchesSearch(atTable, "A12"), false);
  assert.equal(matchesSearch(order("A1", "new", 1), "304"), false);
});

test("résumé par étape", () => {
  const orders = [order("A1", "new", 1), order("A2", "prep", 1), order("A3", "announced", 1), order("A4", "served", 1), order("A5", "cancelled", 1)];
  assert.deepEqual(countByStage(orders), { new: 2, announced: 1, served: 1, cancelled: 1 });
});

test("temps : attente en cours, durée totale une fois terminée", () => {
  assert.equal(waitText(order("A1", "new", 12), now), "12 min");
  assert.equal(waitText(order("A2", "served", 30, 18), now), "remise en 12 min");
  assert.equal(waitText(order("A3", "served", 30, 18, 304), now), "partie en 12 min");
  assert.equal(waitText(order("A4", "cancelled", 10, 7), now), "annulée après 3 min");
});

test("en-tête de la caisse : nombre réel de commandes en cours", () => {
  assert.equal(summaryLabel([]), "Mes commandes · 0 en cours");
  assert.equal(summaryLabel([order("A1", "new", 1), order("A2", "prep", 1), order("A3", "announced", 1), order("A4", "served", 1), order("A5", "cancelled", 1)]), "Mes commandes · 3 en cours");
});
