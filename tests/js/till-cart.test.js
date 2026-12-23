// Panier : écocup ou verre rapporté. Mêmes règles que le serveur (OrderPlacement).

import assert from "node:assert/strict";
import { test } from "node:test";
import { Cart, indexMenu } from "../../public/js/till-cart.js";

const product = (id, name, priceCents, hasDeposit) => ({ id, name, priceCents, hasDeposit, goesToKitchen: false, components: [], remainingStock: null });
const menu = (depositCents = 100) => indexMenu({ event: { depositCents }, products: [product(1, "Bière", 300, true), product(2, "Café", 100, false)] });
const deposit = (cart, m) => cart.lines(m).find((line) => line.kind === "consigne")?.quantity ?? 0;

test("une consigne par boisson, sauf verre rapporté", () => {
  const m = menu();
  const cart = new Cart();
  cart.add(1); cart.add(1); cart.add(1); cart.add(2);
  assert.equal(deposit(cart, m), 3);
  cart.bringGlass(1); cart.bringGlass(1);
  assert.equal(deposit(cart, m), 1);
  assert.equal(cart.total(m), 900 + 100 + 100);
  assert.deepEqual(cart.payloadLines(), [{ productId: 1, quantity: 3, glassesBrought: 2 }, { productId: 2, quantity: 1 }]);
  cart.takeCup(1);
  assert.equal(deposit(cart, m), 2);
});

test("jamais plus de verres rapportés que de boissons", () => {
  const m = menu();
  const cart = new Cart();
  cart.add(1);
  cart.bringGlass(1); cart.bringGlass(1);
  assert.equal(cart.glassesFor(1), 1);
  assert.equal(deposit(cart, m), 0, "tous rapportés : pas de ligne de consigne");
  cart.add(1);
  assert.equal(deposit(cart, m), 1, "la boisson ajoutée est en écocup");
  cart.bringGlass(1);
  cart.remove(1);
  assert.equal(cart.glassesFor(1), 1);
  cart.remove(1);
  cart.add(1);
  assert.equal(cart.glassesFor(1), 0, "ligne retirée : on repart de l'écocup");
  cart.takeCup(1);
  assert.equal(cart.glassesFor(1), 0);
});

test("sans consigne, rien à rapporter", () => {
  const cart = new Cart();
  cart.add(2);
  cart.bringGlass(2);
  assert.equal(cart.lines(menu()).find((line) => line.productId === 2).glasses, 0);

  cart.add(1);
  cart.bringGlass(1);
  cart.keepOnly(menu(0));
  assert.deepEqual(cart.payloadLines(), [{ productId: 2, quantity: 1 }, { productId: 1, quantity: 1 }]);
});

test("vider le panier oublie les verres rapportés", () => {
  const cart = new Cart();
  cart.add(1);
  cart.bringGlass(1);
  cart.clear();
  cart.add(1);
  assert.equal(deposit(cart, menu()), 1);
});

test("participation APE : une ligne par personne, au prix de l'événement", () => {
  const m = indexMenu({ event: { depositCents: 100, participationCents: 500 }, takesParticipations: true, products: [product(1, "Bière", 300, true)] });
  const cart = new Cart();
  assert.equal(cart.isEmpty(), true);
  cart.changeParticipants(1); cart.changeParticipants(1); cart.changeParticipants(1);
  assert.equal(cart.isEmpty(), false, "participation seule : commande possible");
  assert.equal(cart.hasParticipation(), true);
  cart.add(1);
  assert.deepEqual(cart.lines(m).map(({ kind, quantity, totalCents }) => [kind, quantity, totalCents]), [["participation", 3, 1500], ["article", 1, 300], ["consigne", 1, 100]]);
  assert.equal(cart.total(m), 1900);
  cart.keepOnly({ ...m, takesParticipations: false });
  assert.equal(cart.participants, 0, "caisse qui ne l'encaisse plus");
  cart.changeParticipants(-1);
  assert.equal(cart.participants, 0);
  cart.changeParticipants(2);
  cart.clear();
  assert.equal(cart.hasParticipation(), false);
});
