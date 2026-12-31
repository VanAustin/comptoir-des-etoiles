// Point d'entrée de la tablette (public/js/entry-rules.js).
// Lancement : docker compose run --rm jstest

import { test } from "node:test";
import assert from "node:assert/strict";
import { entryUrl, isEventClosed, isWaiting, keptOrdersMessage, mustAskBeforePairing, openingMessage, opensLater, waitingKeptMessage, welcomeMessage } from "../../public/js/entry-rules.js";

const urls = { pairUrl: "/appairer", tillUrl: "/caisse", kitchenUrl: "/cuisine", arrivalsUrl: "/arrivees", waitingUrl: "/attente" };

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

test("événement pas activé : écran d'attente, même sans réseau ; jumelage d'avant ce réglage : ouvert", () => {
  assert.equal(entryUrl({ device: { role: "caisse", event: { active: false } } }, urls), "/attente");
  assert.equal(entryUrl({ device: { role: "caisse", event: { active: true } } }, urls), "/caisse");
  assert.equal(entryUrl({ device: { role: "caisse", event: { active: false } }, refused: "retirée" }, urls), "/appairer");
  assert.equal(isWaiting({ role: "caisse", event: { name: "Loto" } }), false);
});

test("refus « événement pas actif » reconnu, sans le confondre avec un rôle refusé", () => {
  assert.equal(isEventClosed({ status: 403, data: { code: "event_not_active" } }), true);
  assert.equal(isEventClosed({ status: 403, data: {} }), false);
  assert.equal(isEventClosed({ status: 401, data: { code: "event_not_active" } }), false);
  assert.equal(isEventClosed(new Error("panne")), false);
});

test("quand l'événement ouvre-t-il ?", () => {
  const event = { name: "Carnaval", date: "2027-02-27" };
  assert.equal(openingMessage(event, new Date(2027, 1, 26, 23, 50)), "L'événement ouvre le samedi 27 février.");
  assert.equal(openingMessage(event, new Date(2027, 1, 27, 8, 0)), "L'événement ouvre aujourd'hui.");
  assert.equal(openingMessage(event, new Date(2027, 1, 28, 1, 0)), "« Carnaval » n'est plus l'événement ouvert.");
  assert.equal(openingMessage({ name: "Fête", date: "2027-05-01" }, new Date(2027, 1, 1)), "L'événement ouvre le samedi 1er mai.");
  assert.equal(openingMessage({}, new Date()), "L'événement n'est pas encore ouvert.");
});

test("écran gardé allumé seulement à partir du jour de l'événement", () => {
  const event = { date: "2027-02-27" };
  assert.equal(opensLater(event, new Date(2027, 1, 26, 23, 59)), true);
  assert.equal(opensLater(event, new Date(2027, 1, 27, 0, 1)), false);
  assert.equal(opensLater(event, new Date(2027, 1, 28)), false);
  assert.equal(opensLater({}, new Date()), false);
});

test("écran d'attente : commandes gardées annoncées", () => {
  assert.equal(waitingKeptMessage(0), null);
  assert.match(waitingKeptMessage(1), /^1 commande encaissée est gardée/);
  assert.match(waitingKeptMessage(2), /^2 commandes encaissées sont gardées/);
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
