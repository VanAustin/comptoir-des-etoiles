// Écran Caisse : la grille à gauche ; à côté, le panier, puis le paiement et le numéro à sa place.
// Ici : le démarrage, le panier et l'envoi de la commande. Le reste est dans les fichiers till-*.js.
// Le serveur recalcule prix, consigne, total et monnaie : les montants affichés
// après validation sont ceux de sa réponse.

import { apiFetch, apiPoll, ApiError } from "./api.js";
import { getMenuCache, getNumbering, getPairing, markEventClosed, markRefused, saveMenuCache, saveNumbering } from "./device-store.js";
import { isEventClosed, isWaiting } from "./entry-rules.js";
import { el } from "./dom.js";
import { changeBreakdown, describeBreakdown } from "./cash.js";
import { formatEuros } from "./money.js";
import { Lane, Poller } from "./poller.js";
import { Cart, MAX_QUANTITY, indexMenu, newUuid } from "./till-cart.js";
import { DonePanel } from "./till-done.js";
import { TillGrid } from "./till-grid.js";
import { TillHandover } from "./till-handover.js";
import { TillOutbox } from "./till-outbox.js";
import { renderOutboxPanel } from "./till-outbox-panel.js";
import { PaymentPanel } from "./till-payment.js";
import { TablePad } from "./till-table-pad.js";
import { TillTracking } from "./till-tracking.js";
import { SoldOutPanel } from "./sold-out-panel.js";
import { applySoldOut, buttonLabel, markable } from "./sold-out-rules.js";
import { tableForOrder, tableMessage } from "./table-rules.js";
import { showWelcome } from "./welcome.js";

/** Au-delà, une commande sans réponse part dans la file d'attente de la tablette. */
const SEND_TIMEOUT_MS = 6000;
/** Le bouton suivant prend la place du précédent : un double appui ne doit pas l'actionner. */
const DOUBLE_TAP_MS = 400;

/** Même seuil que till.css : la grille au-dessus, le panneau dessous ou à sa place. */
const PHONE = window.matchMedia("(max-width: 640px)");

const $ = (id) => document.getElementById(id);
/** Pages entières, et étapes de la commande dans le panneau à côté de la grille (vue « main »). */
const views = { status: $("till-status"), main: $("till-main"), track: $("till-track-view"), outbox: $("till-outbox-view"), soldout: $("till-soldout-view") };
const stages = { cart: $("till-cart"), pay: $("till-pay"), table: $("till-table-view"), done: $("till-done") };
/** Page ou étape affichée. */
let current = "status";
let shownAt = 0;

const cart = new Cart();
let menu = null;
let nextNumber = 1;
let numberingScope = "";
/** Dernière tentative d'envoi : renvoyée avec le même UUID si rien n'a changé (pas de doublon). */
let attempt = null;
let sending = false;
/** Service à table : numéro choisi pour la commande en cours (null : au comptoir). */
let tableNumber = null;

/** Étape affichée avant d'ouvrir un panneau (suivi, commandes en attente), pour y revenir. */
let returnTo = "cart";
/** Commande refusée (article retiré…) : le menu est relu même pendant le paiement. */
let menuRefused = false;
/** Message du serveur quand la tablette n'est plus jumelée ; on quitte la caisse dès que c'est possible. */
let refusal = null;
/** Pages que l'on peut quitter sans perdre une commande payée ni le numéro à donner. */
const LEAVE_FROM = ["status", "cart", "track", "outbox", "soldout"];
/** Pages ouvertes par-dessus la commande, avec un retour. */
const PANELS = ["track", "outbox", "soldout"];
/** Menu lu dans la tablette faute de réseau au démarrage. */
let menuFromCache = false;
/** Caisse qui encaisse : une commande en attente n'est envoyée qu'avec le même jumelage. */
let owner = null;

const grid = new TillGrid({ cart, onAdd: addProduct });

const payment = new PaymentPanel({
  total: () => cart.total(menu),
  offerBlocked: () => {
    if (cart.depositReturns > 0) {
      return "« Offert » impossible avec un retour de consigne : il se rend en espèces, dans une commande à part.";
    }
    return cart.hasParticipation()
      ? "« Offert » impossible : la participation APE se paie. Encaissez-la seule, puis les consommations du membre dans une seconde commande, en « Offert »."
      : null;
  },
  articlesValue: () => cart.lines(menu).filter((line) => line.kind === "article").reduce((sum, line) => sum + line.totalCents, 0),
  isSending: () => sending,
  isRetry: () => attempt !== null,
  onBack: backToCart,
  onConfirm: submitOrder,
});

const tablePad = new TablePad({
  onClose: (table) => {
    if (table !== undefined) {
      tableNumber = table;
    }
    backToCart();
  },
});

const done = new DonePanel({
  onNext: () => {
    // Le délai d'une vente directe peut finir alors qu'un panneau est ouvert : on y reviendra
    if (current === "done") {
      backToCart();
    } else if (returnTo === "done") {
      returnTo = "cart";
    }
  },
});

function openPanel(name) {
  if (current === name || sending) {
    return false;
  }
  if (!PANELS.includes(current)) {
    returnTo = current;
  }
  show(name);
  return true;
}

function closePanel() {
  show(returnTo);
  if (returnTo in stages) {
    render();
  }
}

function backToCart() {
  show("cart");
  render();
}

/** La commande est figée pendant le paiement (et la saisie de la table) : ni la grille ni le menu ne la changent. */
function cartIsOpen() {
  return (current === "cart" || current === "done") && !sending;
}

/** Suivi et menu passent par la même file : jamais deux requêtes à la fois. */
const lane = new Lane();

const tracking = new TillTracking({
  lane,
  onOpen: () => {
    if (openPanel("track")) {
      // Jamais le champ de recherche : le clavier tactile cacherait la moitié de la liste
      $("track-close").focus({ preventScroll: true });
    }
  },
  onClose: closePanel,
  onData: (data) => handover.receive(data),
  onReachable: () => handover.flush(),
  onFatal: refuse,
});

/** « À remettre au comptoir ». Une commande encore dans la file n'est pas connue du serveur : son « Donné » attend. */
const handover = new TillHandover({ isQueued: (uuid) => outbox.entries.some((entry) => entry.uuid === uuid) });

const outbox = new TillOutbox({ onChange: () => renderOutbox() });

/**
 * Menu relu toutes les 30 secondes (stocks des autres caisses, prix modifiés, articles retirés),
 * seulement quand la grille est libre : pendant le paiement, la commande ne doit pas changer sous les yeux
 * du caissier. Relu dès le retour sur la grille si l'heure est passée.
 */
const menuPoller = new Poller("/api/menu", {
  kind: "menu",
  lane,
  blocked: () => !menu || !cartIsOpen(),
  onData: (data) => {
    // Relu après une vente, le menu peut arriver alors que le client suivant paie déjà
    if (!cartIsOpen() && !menuRefused) {
      return false; // Paiement commencé entre-temps : la commande ne change pas
    }
    applyMenu(data, { fromCache: false }).catch(() => {});
    return true;
  },
  onFatal: refuse,
});

/** Affiche une page (status, track, outbox) ou une étape de la commande (cart, pay, table, done). */
function show(name) {
  const samePage = current in stages && name in stages;
  current = name;
  shownAt = performance.now();
  for (const [key, view] of Object.entries(views)) {
    view.hidden = key !== (name in stages ? "main" : name);
  }
  if (name in stages) {
    for (const [key, stage] of Object.entries(stages)) {
      stage.hidden = key !== name;
    }
    // Téléphone : la grille s'efface devant le paiement et le numéro (till.css)
    views.main.dataset.stage = name;
    $("till-menu").inert = !cartIsOpen() && name !== "done";
    $("till-side").scrollTop = 0;
  }
  // Tablette : la grille ne bouge pas quand le panneau change, le prochain appui tombe au bon endroit
  if (!samePage || PHONE.matches) {
    window.scrollTo(0, 0);
  }
  handover.close();
  renderOutbox();
  if (refusal && LEAVE_FROM.includes(name)) {
    leaveForPairing();
  } else if (cartIsOpen()) {
    menuPoller.pollIfDue();
  }
}

$("till-side").addEventListener("click", (event) => {
  // Boutons d'action seulement : un billet ou « Carte bancaire » touché très vite compte toujours
  if (performance.now() - shownAt < DOUBLE_TAP_MS && event.target.closest(".row:not(.segmented) .btn, #done-next")) {
    event.preventDefault();
    event.stopPropagation();
  }
}, { capture: true });

/** Message bloquant : tablette non jumelée, serveur injoignable… */
function showStatus(message, { pairLink = false, retry = false } = {}) {
  $("till-status-text").textContent = message;
  $("till-status-link").hidden = !pairLink;
  $("till-status-retry").hidden = !retry;
  show("status");
}

/**
 * 401 : la tablette n'est plus jumelée (retirée, expirée, autre événement activé). Retour à la page
 * de jumelage, mais jamais pendant un encaissement : la commande payée est d'abord gardée dans la
 * tablette, et son numéro donné au client. Événement pas actif : de même, vers l'écran d'attente.
 * Autre 403 : rôle refusé, expliqué ici.
 */
function refuse(error) {
  if (!isRefusal(error)) {
    showStatus(error.message, { pairLink: true });
    return;
  }
  refusal = { message: error.message, closed: isEventClosed(error) };
  if (LEAVE_FROM.includes(current)) {
    leaveForPairing();
  }
}

async function leaveForPairing() {
  if (refusal.closed) {
    await markEventClosed().catch(() => {});
    window.location.replace($("till-status").dataset.waitingUrl);
    return;
  }
  await markRefused(refusal.message).catch(() => {});
  window.location.replace($("till-status-link").href);
}

/** La tablette ne peut plus encaisser : plus jumelée, ou événement pas actif. */
function isRefusal(error) {
  return error.status === 401 || isEventClosed(error);
}

function showMessage(element, message) {
  element.textContent = message;
  element.hidden = !message;
}

// --- Démarrage et menu ---

async function start() {
  let pairing = null;
  try {
    pairing = await getPairing();
  } catch {
    showStatus("Ce navigateur ne permet pas d'enregistrer le jumelage. Utilisez Chrome, hors navigation privée.");
    return;
  }
  if (!pairing || pairing.refused) {
    window.location.replace($("till-status-link").href);
    return;
  }
  if (isWaiting(pairing.device)) {
    window.location.replace($("till-status").dataset.waitingUrl);
    return;
  }
  if (pairing.device?.role !== "caisse") {
    showStatus("Cette tablette n'est pas une caisse. Ouvrez l'écran prévu pour son rôle.", { pairLink: true });
    return;
  }
  owner = { tillLetter: pairing.device.tillLetter, event: pairing.device.event?.name ?? "" };
  await outbox.start(owner);
  await handover.start(owner);
  await loadMenu();
}

/** Premier chargement du menu (ou bouton « Réessayer ») ; ensuite, menuPoller le tient à jour. */
async function loadMenu() {
  let data;
  let etag = null;
  let fromCache = false;
  try {
    ({ data, etag } = await lane.run(() => apiPoll("/api/menu", null)));
  } catch (error) {
    if (error instanceof ApiError && (error.status === 401 || error.status === 403)) {
      refuse(error);
      return;
    }
    // Pas de réseau au démarrage : dernier menu reçu par cette caisse
    const cached = await getMenuCache().catch(() => null);
    if (!cached || cached.owner?.tillLetter !== owner.tillLetter || cached.owner?.event !== owner.event) {
      showStatus(`${error.message} Le menu n'a encore jamais été reçu par cette caisse.`, { retry: true });
      return;
    }
    data = cached.data;
    fromCache = true;
  }
  const initial = !menu;
  await applyMenu(data, { fromCache });
  if (initial) {
    show("cart");
  }
  // Sans réseau au démarrage : le poller réessaie (3 s, 6 s…) et remplace le menu gardé
  menuPoller.start({ immediate: fromCache, etag });
}

async function applyMenu(data, { fromCache }) {
  menuFromCache = fromCache;
  if (!fromCache) {
    saveMenuCache({ owner, data }).catch(() => {});
  }

  menu = indexMenu(data);
  cart.keepOnly(menu);
  // Menu gardé avant l'arrivée du réglage : avec cuisine
  tracking.setEnabled(menu.event.withKitchen !== false);
  // Sans cuisine ou en vente directe, tout est remis à l'encaissement : pas de colonne
  handover.setEnabled(menu.event.withKitchen !== false && !menu.directSale);
  tracking.setTableService(menu.event.tableService === true);
  $("till-who").textContent = `Caisse ${menu.tillLetter} · ${menu.event.name}`;
  // Menu gardé avant l'arrivée du réglage : moyens par défaut
  payment.setMethods(menu.paymentMethods);
  $("till-methods").hidden = !menu.paymentMethodsLabel;
  $("till-methods").textContent = menu.paymentMethodsLabel ?? "";

  // Numérotation : on reprend après le plus grand numéro connu, ici ou sur le serveur
  numberingScope = `${menu.event.name}|${menu.event.date}|${menu.tillLetter}`;
  const stored = await getNumbering().catch(() => null);
  const local = stored?.scope === numberingScope ? stored.next : 1;
  nextNumber = Math.max(local, menu.lastNumber + 1);

  render();
  renderSoldOutButton();
  renderOutbox();
}

async function setNextNumber(number) {
  nextNumber = number;
  await saveNumbering({ scope: numberingScope, next: number }).catch(() => {});
}

// --- Affichage de la caisse ---

function render() {
  grid.render(menu);
  renderCart();
}

function addProduct(id) {
  if (!cartIsOpen() || menu.byId.get(id).soldOut) {
    return;
  }
  handover.close();
  // Numéro encore affiché : toucher un article commence la commande suivante
  if (current === "done") {
    done.next();
  }
  if (!cart.add(id)) {
    showMessage($("till-cart-error"), "Limite atteinte : 99 exemplaires par article et 50 articles différents par commande.");
    return;
  }
  showMessage($("till-cart-error"), "");
  render();
  showLine(id);
}

/** Panier long : la ligne touchée reste visible, sans faire défiler la page. */
function showLine(id) {
  const box = $("till-lines");
  const row = box.querySelector(`[data-product="${id}"]`);
  if (row && box.scrollHeight > box.clientHeight) {
    box.scrollTop += row.getBoundingClientRect().bottom - box.getBoundingClientRect().bottom + 4;
  }
}

function stepper(label, quantity, { onLess, onMore, canMore = true, canLess = true }) {
  return el("span", { class: "q" }, [
    el("button", { text: "−", attrs: { type: "button", "aria-label": `Retirer un ${label}`, disabled: !canLess }, on: { click: onLess } }),
    el("b", { class: "num", text: String(quantity) }),
    el("button", { text: "+", attrs: { type: "button", "aria-label": `Ajouter un ${label}`, disabled: !canMore }, on: { click: onMore } }),
  ]);
}

function renderCart() {
  const lines = cart.lines(menu);
  const rows = lines.map((line) => {
    let quantity;
    // Marqué épuisé alors qu'il était déjà au panier : signalé, encore encaissable (le dernier, peut-être)
    const soldOut = line.kind === "article" && menu.byId.get(line.productId).soldOut === true;
    if (line.kind === "article") {
      quantity = stepper(line.label, line.quantity, {
        onLess: () => { cart.remove(line.productId); render(); },
        onMore: () => addProduct(line.productId),
        canMore: line.quantity < MAX_QUANTITY && !soldOut,
      });
    } else if (line.kind === "participation") {
      quantity = stepper("participant", line.quantity, {
        onLess: () => { cart.changeParticipants(-1); render(); },
        onMore: () => { cart.changeParticipants(1); render(); },
        canMore: line.quantity < MAX_QUANTITY,
      });
    } else if (line.kind === "retour_consigne") {
      quantity = stepper("gobelet rendu", line.quantity, {
        onLess: () => { cart.changeReturns(-1); render(); },
        onMore: () => { cart.changeReturns(1); render(); },
        canMore: line.quantity < MAX_QUANTITY,
      });
    } else {
      // Consigne : ajoutée automatiquement, non modifiable
      quantity = el("span", { class: "q auto num", text: `${line.quantity} ×` });
    }
    // Où part l'article : à la passe, ou remis ici (sans intérêt si tout est remis à l'encaissement)
    const kitchen = line.kind === "article" && menu.byId.get(line.productId).goesToKitchen;
    const destination = line.kind === "article" && handover.enabled
      ? el("span", { class: kitchen ? "dest" : "dest dest-counter", text: kitchen ? "cuisine" : "à remettre" })
      : null;
    return el("div", { class: `line line-${line.kind}`, attrs: { "data-product": line.productId } }, [
      el("span", {}, [line.label, soldOut ? el("span", { class: "pill st-cancelled line-soldout", text: "Épuisé" }) : null]),
      quantity,
      el("span", { class: "price" }, [el("span", { class: "num", text: formatEuros(line.totalCents) }), destination]),
      line.deposit ? glassChoice(line) : null,
    ]);
  });

  $("till-lines").replaceChildren(...(rows.length ? rows : [el("p", { class: "empty", text: "Touchez un article pour l'ajouter." })]));
  // Un retour de consigne se rend en espèces
  $("till-add-return").hidden = menu.depositCents === 0 || cart.depositReturns > 0 || !payment.accepts("cash");
  // Participation APE : caisse de l'entrée seulement (réglage de la tablette)
  $("till-add-participation").hidden = menu.participationCents === 0 || !menu.takesParticipations || cart.participants > 0;
  $("till-note-field").hidden = !cart.hasKitchenItem(menu);
  renderTable();
  $("till-total").textContent = formatEuros(cart.total(menu));
  const count = lines.filter((line) => line.kind === "article").reduce((sum, line) => sum + line.quantity, 0);
  $("till-mini").hidden = cart.isEmpty();
  const persons = cart.participants;
  const summary = [
    count > 0 || persons === 0 ? `${count} article${count > 1 ? "s" : ""}` : null,
    persons > 0 ? `${persons} participation${persons > 1 ? "s" : ""}` : null,
  ].filter(Boolean).join(" · ");
  $("till-mini-text").textContent = `${summary} · ${formatEuros(cart.total(menu))}`;
  $("till-next").textContent = `N° ${menu.tillLetter}${nextNumber}`;
  $("till-checkout").disabled = cart.isEmpty();
  $("till-clear").disabled = cart.isEmpty();
}

/**
 * Boisson avec consigne : verres rapportés par les clients (consigne non facturée), les autres en écocup.
 * Plus de verres que de boissons (3 verres pour 1 bière) : les verres en trop sont des retours de consigne.
 */
function glassChoice(line) {
  const cups = line.quantity - line.glasses;
  return el("div", { class: "glass-row" }, [
    el("span", { class: "glass-label" }, [
      el("span", { text: "Verres rapportés" }),
      el("small", { text: cups > 0 ? `${cups} écocup${cups > 1 ? "s" : ""} + ${formatEuros(cups * menu.depositCents)}` : "pas de consigne" }),
    ]),
    stepper("verre rapporté", line.glasses, {
      onLess: () => { cart.takeCup(line.productId); render(); },
      onMore: () => {
        if (line.glasses < line.quantity) {
          cart.bringGlass(line.productId);
        } else {
          cart.changeReturns(1);
        }
        render();
      },
      canLess: line.glasses > 0,
      // Verres en trop : rendus en espèces, comme un retour de consigne
      canMore: line.glasses < line.quantity || (payment.accepts("cash") && cart.depositReturns < MAX_QUANTITY),
    }),
  ]);
}

$("till-add-return").addEventListener("click", () => { cart.changeReturns(1); render(); });
$("till-add-participation").addEventListener("click", () => { cart.changeParticipants(1); render(); });
$("till-clear").addEventListener("click", () => { clearCart(); showMessage($("till-cart-error"), ""); render(); });

/** Vide la commande en cours, remarque et table comprises. */
function clearCart() {
  cart.clear();
  tableNumber = null;
  $("till-note").value = "";
  renderNoteCount();
}

function renderNoteCount() {
  $("till-note-count").textContent = `${$("till-note").value.length}/140`;
}

$("till-note").addEventListener("input", renderNoteCount);

// --- Service à table (Loto) ---

/** Bouton « Table » du panier, et ce que deviendra la commande. */
function renderTable() {
  // Réglage décoché entre-temps : une table déjà choisie reste visible, et retirable (« Sans table »)
  $("till-table-field").hidden = !menu.event.tableService && tableNumber === null;
  $("till-table").textContent = tableNumber === null ? "Table" : `Table ${tableNumber}`;
  $("till-table").setAttribute("aria-pressed", tableNumber === null ? "false" : "true");
  const message = cart.isEmpty() ? null : tableMessage({ table: tableNumber, kitchen: cart.hasKitchenItem(menu), counter: cart.hasCounterItem(menu) });
  $("till-table-hint").hidden = message === null;
  $("till-table-hint").textContent = message ?? "";
}

$("till-table").addEventListener("click", () => {
  tablePad.open(tableNumber);
  show("table");
  $("table-ok").focus();
});
$("till-status-retry").addEventListener("click", () => {
  showStatus("Chargement du menu…");
  loadMenu();
});

// --- Paiement ---

$("till-checkout").addEventListener("click", () => {
  if (cart.isEmpty()) {
    return;
  }
  done.forgetLast();
  payment.open();
  show("pay");
});

// --- Envoi de la commande ---

function orderPayload() {
  return {
    paymentMethod: payment.method,
    // Carte ou offert : pas d'espèces reçues
    ...(["cash", "mixed"].includes(payment.method) ? { amountReceivedCents: payment.receivedCents() } : {}),
    ...(payment.method === "mixed" ? { cardCents: payment.cardCents() } : {}),
    lines: cart.payloadLines(),
    depositReturns: cart.depositReturns,
    ...(cart.participants > 0 ? { participants: cart.participants } : {}),
    // Remarque pour la cuisine : le serveur la nettoie et l'ignore sans article cuisine
    ...(cart.hasKitchenItem(menu) && $("till-note").value.trim() ? { note: $("till-note").value.trim() } : {}),
    // Service à table : seulement avec un article cuisine (boissons seules : au comptoir)
    ...(tableForOrder(tableNumber, cart.hasKitchenItem(menu)) !== null ? { tableNumber } : {}),
  };
}

async function submitOrder() {
  if (sending) {
    return; // Double appui
  }
  const content = orderPayload();
  const key = JSON.stringify(content);
  // Même contenu qu'un envoi resté sans réponse : même UUID, le serveur ne crée pas de doublon
  if (!attempt || attempt.key !== key) {
    attempt = { key, uuid: newUuid(), createdAt: new Date().toISOString() };
  }

  sending = true;
  payment.showError("");
  payment.render();

  try {
    // Réseau absent il y a un instant : directement dans la file, sans faire attendre le client
    if (outbox.offline || !navigator.onLine) {
      await queueOrder(content);
      return;
    }
    const order = await sendWithNumbering(content);
    attempt = null;
    await setNextNumber(order.number + 1);
    handover.add({
      uuid: order.uuid,
      displayNumber: order.displayNumber,
      tableNumber: order.tableNumber ?? null,
      createdAt: order.createdAt,
      lines: order.lines.filter((line) => line.kind === "article" && !line.goesToKitchen).map(({ label, quantity }) => ({ label, quantity })),
    });
    showDone(order);
    tracking.refresh();
    clearCart();
    menuPoller.poll({ forced: true }); // Stocks à jour pour la commande suivante
    outbox.noteSuccess(); // Le réseau est là : les commandes en attente partent aussi
  } catch (error) {
    if (isNetworkFailure(error)) {
      outbox.noteFailure();
      await queueOrder(content);
    } else if (isRefusal(error)) {
      // Plus jumelée ou événement fermé, mais le client a payé : commande gardée dans la tablette, puis changement de page
      refuse(error);
      await queueOrder(content);
    } else {
      await handleSendError(error);
    }
  } finally {
    sending = false;
    if (current === "pay") {
      payment.render();
    }
  }
}

/** Envoie la commande ; si le numéro est déjà pris, reprend le numéro libre indiqué et renvoie une fois. */
async function sendWithNumbering(content) {
  const body = (number) => ({ uuid: attempt.uuid, number, createdAt: attempt.createdAt, ...content });
  try {
    return await apiFetch("/api/orders", { method: "POST", body: body(nextNumber), timeout: SEND_TIMEOUT_MS });
  } catch (error) {
    if (error instanceof ApiError && error.status === 409 && error.data?.nextNumber) {
      await setNextNumber(error.data.nextNumber);
      return apiFetch("/api/orders", { method: "POST", body: body(nextNumber), timeout: SEND_TIMEOUT_MS });
    }
    throw error;
  }
}

/** Pas de réponse du serveur (réseau, délai dépassé, serveur indisponible) : la commande part dans la file. */
function isNetworkFailure(error) {
  return !(error instanceof ApiError) || error.status === 0 || error.status >= 500 || error.status === 429;
}

/**
 * Garde la commande dans la tablette : le client a payé et reçoit son numéro. Même UUID
 * que la tentative en cours : si le serveur l'avait reçue malgré tout, il n'y aura pas de doublon.
 */
async function queueOrder(content) {
  const number = nextNumber;
  // Offert : rien d'encaissé, ni consigne
  const offered = content.paymentMethod === "offered";
  const total = offered ? 0 : cart.total(menu);
  const counterLines = content.lines
    .map(({ productId, quantity }) => ({ product: menu.byId.get(productId), quantity }))
    .filter(({ product }) => !product.goesToKitchen)
    .map(({ product, quantity }) => ({ label: product.name, quantity }));
  const entry = {
    uuid: attempt.uuid,
    number,
    displayNumber: `${menu.tillLetter}${number}`,
    createdAt: attempt.createdAt,
    body: { uuid: attempt.uuid, number, createdAt: attempt.createdAt, ...content, offline: true },
    // Détail gardé pour la caisse (liste « En attente », ressaisie si le serveur refusait)
    lines: cart.lines(menu)
      .filter((line) => !offered || line.kind === "article")
      .map(({ label, quantity, totalCents }) => ({ label, quantity, totalCents: offered ? 0 : totalCents })),
    totalCents: total,
    paymentMethod: content.paymentMethod,
    receivedCents: content.amountReceivedCents ?? null,
    cardCents: content.cardCents ?? 0,
    kitchen: cart.hasKitchenItem(menu),
    counter: cart.hasCounterItem(menu),
    tableNumber: content.tableNumber ?? null,
  };
  try {
    await outbox.add(entry);
  } catch {
    payment.showError("Commande non enregistrée : la tablette n'a pas pu la garder en mémoire. Touchez « Réessayer ».");
    return;
  }
  attempt = null;
  await setNextNumber(number + 1);
  handover.add({ uuid: entry.uuid, displayNumber: entry.displayNumber, tableNumber: entry.tableNumber, createdAt: entry.createdAt, lines: counterLines });
  showDoneOffline(entry);
  clearCart();
}

async function handleSendError(error) {
  attempt = null;
  if (error.status === 403) {
    showStatus(error.message, { pairLink: true });
    return;
  }
  if (error.status === 422) {
    // Menu modifié entre-temps (article retiré…) : on le recharge
    menuRefused = true;
    await menuPoller.poll({ forced: true });
    menuRefused = false;
  }
  payment.showError(error.message);
}

// --- Commandes en attente d'envoi ---

function renderOutbox() {
  const pending = outbox.pending.length;
  const blocked = outbox.blocked.length;
  const badge = $("till-outbox");
  badge.hidden = pending + blocked === 0;
  badge.classList.toggle("blocked", blocked > 0);
  const waiting = `${pending} en attente d'envoi`;
  badge.textContent = blocked > 0
    ? `À vérifier : ${blocked}${pending ? ` · ${waiting}` : ""}`
    : `${outbox.offline ? "Hors ligne · " : ""}${waiting}`;

  // Menu lu dans la tablette : hors ligne tant que le serveur n'a pas répondu depuis
  const offline = outbox.offline || (menuFromCache && !outbox.reachedServer);
  $("till-offline").hidden = !offline || current === "status";
  if (current === "outbox") {
    renderOutboxPanel(outbox);
  }
}

$("till-outbox").addEventListener("click", () => {
  if (openPanel("outbox")) {
    renderOutboxPanel(outbox);
  }
});
// --- Articles épuisés ---

const soldOutPanel = new SoldOutPanel({
  list: $("soldout-list"),
  error: $("soldout-error"),
  products: () => markable(menu),
  // Affiché ici tout de suite ; les autres caisses le voient en relisant le menu
  onChange: (ids) => {
    applySoldOut(menu.products, ids);
    renderSoldOutButton();
    menuPoller.poll(); // Relu dès le retour sur la grille : une lecture partie avant l'appui serait périmée
  },
  onFatal: refuse,
});

function renderSoldOutButton() {
  const products = markable(menu);
  $("till-soldout").hidden = products.length === 0;
  $("till-soldout").textContent = buttonLabel(products.filter((product) => product.soldOut).length);
}

$("till-soldout").addEventListener("click", () => {
  if (openPanel("soldout")) {
    soldOutPanel.showError("");
    soldOutPanel.render();
  }
});
$("soldout-close").addEventListener("click", closePanel);

$("outbox-close").addEventListener("click", closePanel);
$("outbox-send").addEventListener("click", () => outbox.flush());

// --- Confirmation ---

function openDone(order) {
  done.open({ ...order, directSale: Boolean(menu.directSale) });
  show("done");
  render();
  $("done-next").focus({ preventScroll: true });
}

function keptHelp() {
  if (!refusal) {
    return "Elle partira dès le retour du réseau.";
  }
  return refusal.closed
    ? "L'événement n'est plus actif : la commande reste gardée dans la tablette, prévenez le ou la responsable."
    : "Cette tablette n'est plus jumelée : la commande y reste gardée, prévenez le ou la responsable.";
}

/** Commande gardée dans la tablette : montants calculés ici, faute de réponse du serveur. */
function showDoneOffline(entry) {
  const refund = entry.totalCents < 0;
  const change = refund ? -entry.totalCents : Math.max(0, (entry.receivedCents ?? entry.totalCents) + (entry.cardCents ?? 0) - entry.totalCents);
  openDone({
    lede: "Commande enregistrée sur la tablette",
    number: entry.displayNumber,
    help: (entry.kitchen ? "Pas encore en cuisine : annoncez-la de vive voix. " : "À servir directement au comptoir. ")
      + keptHelp(),
    table: tableMessage({ table: entry.tableNumber ?? null, kitchen: entry.kitchen, counter: entry.counter ?? false }),
    queue: null,
    change: change > 0
      ? { label: refund ? "À rendre au client" : "À rendre", cents: change, breakdown: describeBreakdown(changeBreakdown(change)) }
      : null,
  });
}

/** Commande reçue par le serveur : sa réponse fait référence (état, table, monnaie). */
function showDone(order) {
  const kitchen = order.status !== "served";
  const counter = order.lines.some((line) => line.kind === "article" && !line.goesToKitchen);
  // Commandes déjà en cuisine avant celle-ci : de quoi annoncer l'attente au client
  const ahead = kitchen ? tracking.waitingInKitchen(order.uuid) : null;
  let queue = null;
  if (ahead !== null) {
    queue = ahead === 0 ? "Aucune commande avant celle-ci en cuisine." : `${ahead} commande${ahead > 1 ? "s" : ""} avant celle-ci en cuisine.`;
  }
  openDone({
    lede: kitchen ? "Commande enregistrée, envoyée en cuisine" : "Commande enregistrée",
    number: order.displayNumber,
    help: kitchen ? "Donnez ce numéro au client." : "À servir directement au comptoir.",
    table: tableMessage({ table: order.tableNumber ?? null, kitchen, counter }),
    queue,
    change: order.changeCents
      ? {
        label: order.totalCents < 0 ? "À rendre au client" : "À rendre",
        cents: order.changeCents,
        breakdown: order.changeBreakdown ? describeBreakdown(order.changeBreakdown) : "",
      }
      : null,
  });
}

showWelcome();
start();
