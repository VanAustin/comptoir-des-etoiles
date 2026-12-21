// « À remettre au comptoir » : rien ne se perd hors ligne, rien ne réapparaît après « Donné ».

import assert from "node:assert/strict";
import { test } from "node:test";
import { addOrder, afterSend, countToHandOver, emptyState, give, MAX_ORDERS, receive, toSend, undo, UNDO_MS, visible } from "../../public/js/handover-rules.js";

const order = (n, extra = {}) => ({ uuid: `u${n}`, displayNumber: `A${n}`, tableNumber: null, createdAt: `2027-02-27T18:${String(n).padStart(2, "0")}:00+01:00`, lines: [{ label: "Soda", quantity: 1 }], ...extra });
const numbers = (state, now = 0) => visible(state, now).map((o) => o.displayNumber);
const none = () => false;

test("une commande sans article du comptoir n'apparaît pas, une même commande qu'une fois", () => {
  let state = addOrder(emptyState(), order(1, { lines: [] }));
  assert.deepEqual(numbers(state), []);
  state = addOrder(addOrder(state, order(2)), order(2));
  assert.deepEqual(numbers(state), ["A2"]);
});

test("une réponse partie avant l'encaissement, ou une coupure, ne fait pas disparaître la commande", () => {
  const state = receive(addOrder(emptyState(), order(2)), [order(1)], ["A1"]);
  assert.deepEqual(numbers(state), ["A1", "A2"]);
  // Le serveur la connaît et ne la liste plus (donnée ou annulée) : elle part
  assert.deepEqual(numbers(receive(state, [order(1)], ["A1", "A2"])), ["A1"]);
});

test("« Donné » : annulable 5 secondes, puis retiré et envoyé une fois", () => {
  let state = give(receive(emptyState(), [order(1), order(2)], ["A1", "A2"]), "u1", 1000);
  assert.deepEqual(visible(state, 1000).map((o) => o.given), [true, false]);
  assert.equal(countToHandOver(state), 1);
  assert.deepEqual(toSend(state, 1000 + UNDO_MS - 1, none), []);
  assert.equal(countToHandOver(undo(state, "u1", 2000)), 2);

  const later = 1000 + UNDO_MS;
  assert.deepEqual(numbers(state, later), ["A2"]);
  assert.equal(undo(state, "u1", later), state, "trop tard");
  assert.deepEqual(toSend(state, later, none), ["u1"]);
  state = afterSend(state, "u1", 200);
  assert.deepEqual(toSend(state, later, none), []);
});

test("après l'envoi, une réponse en retard ne la fait pas revenir", () => {
  let state = afterSend(give(receive(emptyState(), [order(1)], ["A1"]), "u1", 0), "u1", 200);
  state = receive(state, [order(1)], ["A1"]);
  assert.deepEqual(numbers(state, UNDO_MS), []);
  state = receive(state, [], ["A1"]);
  assert.deepEqual(state, emptyState(), "plus rien à retenir");
});

test("réponse partie avant même l'encaissement : une commande déjà donnée ne revient pas", () => {
  const state = afterSend(give(addOrder(emptyState(), order(1)), "u1", 0), "u1", 200);
  assert.deepEqual(numbers(receive(state, [], []), UNDO_MS), []);
});

test("donnée hors ligne : l'appui attend que la commande soit envoyée, puis que le serveur réponde", () => {
  let state = give(addOrder(emptyState(), order(1)), "u1", 0);
  assert.deepEqual(toSend(state, UNDO_MS, () => true), [], "commande encore dans la file");
  for (const status of [0, 500, 503, 429, 401]) {
    assert.equal(afterSend(state, "u1", status), state, `${status} : gardé`);
  }
  // Une réponse du serveur sans la commande ne perd pas l'appui
  state = receive(state, [], []);
  assert.deepEqual(toSend(state, UNDO_MS, none), ["u1"]);
  // Refus définitif (annulée entre-temps) : plus d'envoi en boucle
  assert.deepEqual(toSend(afterSend(state, "u1", 409), UNDO_MS, none), []);
});

test("les dernières commandes seulement", () => {
  let state = emptyState();
  for (let n = 1; n <= MAX_ORDERS + 3; n += 1) state = addOrder(state, order(n));
  assert.equal(countToHandOver(state), MAX_ORDERS);
  assert.equal(numbers(state)[0], "A4");
});
