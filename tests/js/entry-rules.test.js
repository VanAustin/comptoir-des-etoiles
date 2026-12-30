// Point d'entrée de la tablette (public/js/entry-rules.js).
// Lancement : docker compose run --rm jstest

import { test } from "node:test";
import assert from "node:assert/strict";
import { entryUrl, keptOrdersMessage, mustAskBeforePairing, welcomeMessage } from "../../public/js/entry-rules.js";

const urls = { pairUrl: "/appairer", tillUrl: "/caisse", kitchenUrl: "/cuisine", arrivalsUrl: "/arrivees" };

test("une tablette jumelée s'ouvre sur l'écran de son rôle", () => {
  assert.equal(entryUrl({ device: { role: "caisse" } }, urls), "/caisse");
  assert.equal(entryUrl({ device: { role: "cuisine" } }, urls), "/cuisine");
  assert.equal(entryUrl({ device: { role: "affichage" } }, urls), "/arrivees");
});

test("non jumelée, refusée par le serveur ou rôle inconnu : page de jumelage", () => {
  assert.equal(entryUrl(null, urls), "/appairer");
  assert.equal(entryUrl({ device: { role: "caisse" }, refused: "retirée" }, urls), "/appairer");
  assert.equal(entryUrl({ device: { role: "autre" } }, urls), "/appairer");
});

test("message après le jumelage, avec l'ancienne tablette à révoquer", () => {
  assert.equal(welcomeMessage({ name: "Caisse buvette" }), "Tablette jumelée : Caisse buvette");
  assert.match(welcomeMessage({ name: "Caisse 2" }, "Caisse 1"), /^Tablette jumelée : Caisse 2\. Pensez à révoquer « Caisse 1 »/);
});

test("commandes gardées : annoncées au singulier et au pluriel, jamais sans raison", () => {
  assert.equal(keptOrdersMessage(0), null);
  assert.equal(keptOrdersMessage(Number.POSITIVE_INFINITY), null);
  assert.match(keptOrdersMessage(1), /^1 commande encaissée reste gardée dans cette tablette\./);
  assert.match(keptOrdersMessage(3), /^3 commandes encaissées restent gardées/);
});

test("iPhone : on demande avant de consommer le code, sauf dans l'application installée", () => {
  assert.equal(mustAskBeforePairing(false), true);
  assert.equal(mustAskBeforePairing(true), false);
  assert.equal(mustAskBeforePairing(undefined), false);
});
