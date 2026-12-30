// Menu de la caisse : articles vendus ici, catégories dans l'ordre réglé, information de stock.

import assert from "node:assert/strict";
import { test } from "node:test";
import { ALL, onSale, sections, stockLabel, tabs } from "../../public/js/till-menu.js";

const product = (name, category, extra = {}) => ({ name, category, soldAlone: true, soldHere: true, ...extra });
const menu = {
  categories: [{ name: "Boissons", color: "ciel" }, { name: "Salé", color: "sable" }, { name: "Cartons", color: "rose" }],
  products: [
    product("Croque", "Salé"),
    product("Pain", "Composants", { soldAlone: false }),
    product("Soda", "Boissons"),
    product("Menu Croque", "Salé"),
    product("Carton", "Cartons", { soldHere: false }),
  ],
};

test("ni les composants, ni les catégories vendues par une autre caisse", () => {
  assert.deepEqual(onSale(menu).map((p) => p.name), ["Croque", "Soda", "Menu Croque"]);
  assert.deepEqual(tabs(menu), [ALL, "Boissons", "Salé"]);
});

test("« Tout » suit l'ordre et les couleurs réglés dans le Menu", () => {
  assert.deepEqual(
    sections(menu).map((s) => [s.name, s.color, s.products.map((p) => p.name)]),
    [["Boissons", "ciel", ["Soda"]], ["Salé", "sable", ["Croque", "Menu Croque"]]],
  );
});

test("un onglet ne montre que sa catégorie", () => {
  assert.deepEqual(sections(menu, "Salé").map((s) => s.name), ["Salé"]);
});

test("menu gardé avant les couleurs : ordre des articles, sans couleur, rien de perdu", () => {
  const old = { products: [{ name: "Croque", category: "Salé" }, { name: "Soda", category: "Boissons" }] };
  assert.deepEqual(sections(old).map((s) => [s.name, s.color, s.products.length]), [["Salé", null, 1], ["Boissons", null, 1]]);
});

test("le stock n'est signalé que s'il est bas", () => {
  assert.equal(stockLabel(null), null);
  assert.equal(stockLabel(undefined), null);
  assert.equal(stockLabel(11), null);
  assert.equal(stockLabel(10), "Reste 10");
  assert.equal(stockLabel(0), "Reste 0");
  assert.equal(stockLabel(-3), "Reste 0");
});
