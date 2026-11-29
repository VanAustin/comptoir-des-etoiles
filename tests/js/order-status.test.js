// Étapes d'une commande : mêmes libellés et couleurs sur tous les écrans.
// Lancé par : docker compose run --rm jstest

import { test } from "node:test";
import assert from "node:assert/strict";

import { canReturnToPass, handOverAction, isLate, minutesSince, shortTime, stage, statusClass, statusLabel } from "../../public/js/order-status.js";

const at = (h, m) => new Date(2026, 11, 18, h, m);
const now = at(20, 30).getTime();
const minutesAgo = (n) => new Date(now - n * 60000).toISOString();

test("libellés : En cuisine, Prête, Remise, Annulée", () => {
  assert.equal(statusLabel({ status: "new" }), "En cuisine");
  assert.equal(statusLabel({ status: "ready" }), "Prête");
  assert.equal(statusLabel({ status: "served", tableNumber: null, updatedAt: at(20, 14) }), "Remise");
  assert.equal(statusLabel({ status: "cancelled" }), "Annulée");
});

test("l'ancienne étape prep s'affiche « En cuisine », avec la même couleur", () => {
  assert.equal(stage("prep"), "new");
  assert.equal(statusLabel({ status: "prep" }), "En cuisine");
  assert.equal(statusClass("prep"), "st-new");
  assert.equal(statusClass("new"), "st-new");
});

test("commande à table servie : Partie, avec la table et l'heure", () => {
  assert.equal(statusLabel({ status: "served", tableNumber: 304, updatedAt: at(20, 14) }), "Partie · table 304 · 20 h 14");
  assert.equal(statusLabel({ status: "served", tableNumber: 7, updatedAt: at(9, 5) }), "Partie · table 7 · 9 h 05");
  // À table mais pas encore partie : libellé ordinaire
  assert.equal(statusLabel({ status: "ready", tableNumber: 304 }), "Prête");
});

test("une couleur par étape", () => {
  assert.deepEqual(["new", "ready", "served", "cancelled"].map(statusClass), ["st-new", "st-ready", "st-served", "st-cancelled"]);
});

test("heure courte", () => {
  assert.equal(shortTime(at(20, 4)), "20 h 04");
  assert.equal(shortTime(at(0, 0)), "0 h 00");
});

test("bouton de la passe : Partie à table, Remise au client au comptoir", () => {
  assert.equal(handOverAction({ tableNumber: 304 }), "Partie");
  assert.equal(handOverAction({ tableNumber: null }), "Remise au client");
  assert.equal(handOverAction({}), "Remise au client");
});

test("retard : 10 minutes ou plus, seulement En cuisine et Prête", () => {
  assert.equal(minutesSince(minutesAgo(12), now), 12);
  assert.equal(minutesSince(minutesAgo(-2), now), 0, "horloge en avance : jamais négatif");
  assert.equal(isLate({ status: "new", createdAt: minutesAgo(9) }, now), false);
  assert.equal(isLate({ status: "new", createdAt: minutesAgo(10) }, now), true);
  assert.equal(isLate({ status: "prep", createdAt: minutesAgo(11) }, now), true);
  assert.equal(isLate({ status: "ready", createdAt: minutesAgo(11) }, now), true);
  assert.equal(isLate({ status: "served", createdAt: minutesAgo(30) }, now), false);
  assert.equal(isLate({ status: "cancelled", createdAt: minutesAgo(30) }, now), false);
});

test("Revenu à la passe : seulement une commande partie depuis moins de 15 minutes", () => {
  assert.equal(canReturnToPass({ status: "served", updatedAt: minutesAgo(14) }, now), true);
  assert.equal(canReturnToPass({ status: "served", updatedAt: minutesAgo(15) }, now), false);
  assert.equal(canReturnToPass({ status: "ready", updatedAt: minutesAgo(1) }, now), false);
});
