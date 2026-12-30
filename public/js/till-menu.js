// Menu de la caisse : ce qui se vend ici, rangé par catégorie, et l'information de stock.
// Fonctions pures : tests/js/till-menu.test.js.

export const ALL = "Tout";
/** Stock affiché dans la case à partir de ce seuil : au-dessus, il n'aide pas à vendre. */
export const LOW_STOCK = 10;

/**
 * Articles de la grille : pas ceux vendus seulement dans les formules, ni les catégories
 * que cette caisse ne vend pas (menu gardé avant ces réglages : tous).
 */
export function onSale(menu) {
  return menu.products.filter((product) => product.soldAlone !== false && product.soldHere !== false);
}

/**
 * Catégories vendues ici, avec leurs articles, dans l'ordre réglé dans le Menu.
 * Menu gardé dans la tablette avant ce réglage : ordre des articles, sans couleur.
 * @returns {{name: string, color: string|null, products: object[]}[]}
 */
export function sections(menu, active = ALL) {
  const groups = new Map((menu.categories ?? []).map(({ name, color }) => [name, { name, color, products: [] }]));
  for (const product of onSale(menu)) {
    if (!groups.has(product.category)) {
      groups.set(product.category, { name: product.category, color: null, products: [] });
    }
    groups.get(product.category).products.push(product);
  }
  return [...groups.values()].filter((group) => group.products.length > 0 && (active === ALL || group.name === active));
}

/** Onglets : « Tout », puis les catégories. */
export function tabs(menu) {
  return [ALL, ...sections(menu).map((group) => group.name)];
}

/**
 * « Reste 4 », ou null s'il n'y a rien à signaler. Jamais une limite : l'article reste vendable, même
 * à 0 (stock de départ approximatif). « Épuisé » est réservé au bouton du même nom (sold-out-rules.js).
 */
export function stockLabel(stock) {
  if (stock === null || stock === undefined || stock > LOW_STOCK) {
    return null;
  }
  return `Reste ${Math.max(0, stock)}`;
}
