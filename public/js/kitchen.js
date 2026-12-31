// Écran Cuisine (la passe) : seul poste qui fait avancer une commande. Mis à jour toutes les
// 3 secondes (2 secondes pendant les 30 secondes qui suivent un changement).
// Deux colonnes : « À annoncer » (bouton « Annoncée », une fois la commande lue aux cuisiniers) et
// « Annoncées » (bouton « Partie » pour une commande à table, quand le plateau part ; « Remise au
// client » au comptoir). En bas, « Parties récemment » (15 minutes) : « Revenu à la passe » remet
// une commande en « Annoncée ».
// Les commandes annoncées d'une même table sont réunies : « Partie » les fait partir ensemble.
// Chaque appui agit tout de suite ; un bandeau « Annuler » reste 5 secondes en bas de l'écran.
// Files d'appuis et état affiché : pass-rules.js.

import { apiFetch, ApiError } from "./api.js";
import { getPairing, markEventClosed, markRefused } from "./device-store.js";
import { isEventClosed, isWaiting } from "./entry-rules.js";
import { showWelcome } from "./welcome.js";
import { el } from "./dom.js";
import { canReturnToPass, isLate, minutesSince, shortTime, stage, statusClass, statusLabel } from "./order-status.js";
import { extraOrderLabel, groupByTable, isDoubleTap, isStale, isTemporary, linesSummary, nextStep, project, queueAfterUndo, returnStep, tableRank, UNDO_SECONDS } from "./pass-rules.js";
import { REQUEST_TIMEOUT_MS } from "./poll-rules.js";
import { Poller } from "./poller.js";
import { keepScreenOn, Sound } from "./screen.js";
import { SoldOutPanel } from "./sold-out-panel.js";
import { applySoldOut, buttonLabel } from "./sold-out-rules.js";
import { counterTitle, zoneBadge } from "./table-rules.js";

const $ = (id) => document.getElementById(id);

/** Commandes en cours telles que le serveur les a renvoyées, de la plus ancienne à la plus récente. */
let orders = [];
/** Commandes parties depuis moins de 15 minutes, la plus récente en premier. */
let recent = [];
/** Écart entre l'heure du serveur et celle de la tablette, en millisecondes. */
let clockOffset = 0;
let firstLoad = true;
/** Appuis pas encore confirmés par le serveur, dans l'ordre, par UUID de commande (voir pass-rules.js). */
const queues = new Map();
/** Fin du dernier envoi, réussi ou refusé (horloge de la tablette). */
let lastSettledAt = -Infinity;
let lastPressAt = -Infinity;
/** Dernier appui, encore annulable : {uuids, kind, timer} ; plusieurs commandes pour une même table. */
let undoable = null;
/** Tickets déjà dessinés, par emplacement et commande : {signature, node}. */
const drawn = new Map();
/** Messages affichés quelques secondes sur un ticket (refus du serveur). */
const notices = new Map();

const sound = new Sound("son-cuisine");
const poller = new Poller("/api/orders", {
  kind: "kitchen",
  onData: receive,
  onSuccess: ({ clockOffset: offset }) => {
    // Les temps d'attente se calculent sur l'heure du serveur (en-tête Date), pas sur celle de la tablette
    if (offset !== null) {
      clockOffset = offset;
    }
    setOffline(null);
    // Connexion revenue : les appuis restés en échec repartent
    for (const uuid of queues.keys()) {
      send(uuid);
    }
  },
  onError: (error) => setOffline(error),
  onFatal: refuse,
});

// --- Articles épuisés ---

let products = [];
const soldOutPanel = new SoldOutPanel({
  list: $("soldout-list"),
  error: $("soldout-error"),
  products: () => products,
  onChange: (ids) => {
    applySoldOut(products, ids);
    renderSoldOutButton(products.filter((product) => product.soldOut).length);
  },
  onFatal: refuse,
});

function renderSoldOutButton(count) {
  $("kitchen-soldout").textContent = buttonLabel(count);
}

function toggleSoldOutPanel(open) {
  $("kitchen-soldout-panel").hidden = !open;
  $("kitchen-soldout").setAttribute("aria-expanded", String(open));
}

async function openSoldOutPanel() {
  toggleSoldOutPanel(true);
  window.scrollTo(0, 0);
  soldOutPanel.showError("");
  await loadSoldOut();
}

/** Relue à chaque ouverture : une caisse a pu marquer un article. */
async function loadSoldOut() {
  try {
    ({ products } = await apiFetch("/api/products", { timeout: REQUEST_TIMEOUT_MS }));
    soldOutPanel.render();
  } catch (error) {
    if (error.status === 401 || error.status === 403) {
      refuse(error);
      return;
    }
    soldOutPanel.showError("La liste des articles n'a pas pu être lue. Prévenez les caisses de vive voix, puis rouvrez cette liste.");
  }
}

$("kitchen-soldout").addEventListener("click", () => {
  if ($("kitchen-soldout-panel").hidden) {
    openSoldOutPanel();
  } else {
    toggleSoldOutPanel(false);
  }
});
$("soldout-close").addEventListener("click", () => {
  toggleSoldOutPanel(false);
  $("kitchen-soldout").focus();
});

const serverNow = () => Date.now() + clockOffset;

function showStatus(message, { pairLink = false } = {}) {
  $("kitchen-status-text").textContent = message;
  $("kitchen-status-link").hidden = !pairLink;
  $("kitchen-status").hidden = false;
  $("kitchen-main").hidden = true;
}

// --- Démarrage ---

/** 401 : tablette plus jumelée, retour à la page de jumelage. Événement pas actif : écran d'attente. Autre 403 : rôle refusé, expliqué ici. */
async function refuse(error) {
  if (error.status === 401) {
    await markRefused(error.message).catch(() => {});
    window.location.replace($("kitchen-status-link").href);
    return;
  }
  if (isEventClosed(error)) {
    await markEventClosed().catch(() => {});
    window.location.replace($("kitchen-status").dataset.waitingUrl);
    return;
  }
  showStatus(error.message, { pairLink: true });
}

async function start() {
  let pairing = null;
  try {
    pairing = await getPairing();
  } catch {
    showStatus("Ce navigateur ne permet pas d'enregistrer le jumelage. Utilisez Chrome, hors navigation privée.");
    return;
  }
  if (!pairing || pairing.refused) {
    window.location.replace($("kitchen-status-link").href);
    return;
  }
  if (isWaiting(pairing.device)) {
    window.location.replace($("kitchen-status").dataset.waitingUrl);
    return;
  }
  if (pairing.device?.role !== "cuisine") {
    showStatus("Cette tablette n'est pas une tablette cuisine. Ouvrez l'écran prévu pour son rôle.", { pairLink: true });
    return;
  }

  $("kitchen-who").textContent = [pairing.device.name, pairing.device.event?.name].filter(Boolean).join(" · ");
  renderSoundButton(await sound.load());
  $("kitchen-sound").hidden = false;
  $("kitchen-soldout").hidden = false;
  keepScreenOn();
  $("kitchen-status").hidden = true;
  $("kitchen-main").hidden = false;
  poller.start();
  // Temps d'attente et « Parties récemment » à jour même quand rien ne change
  setInterval(render, 15000);
}

// Chrome n'autorise le son qu'après un premier toucher sur la page
document.addEventListener("pointerdown", () => {
  sound.unlock();
  setTimeout(renderSoundHint, 300);
}, { once: true });

$("kitchen-sound").addEventListener("click", async () => {
  renderSoundButton(await sound.toggle());
  if (sound.enabled) {
    sound.play("bip");
  }
});

function renderSoundButton(enabled) {
  const button = $("kitchen-sound");
  button.textContent = enabled ? "Son activé" : "Son coupé";
  button.setAttribute("aria-pressed", String(enabled));
  renderSoundHint();
}

function renderSoundHint() {
  $("kitchen-sound-hint").hidden = !sound.enabled || sound.unlocked;
}

// --- Données du serveur ---

function receive(data) {
  // Lue avant la fin d'un envoi : la commande reviendrait un instant dans son ancienne colonne
  if (isStale(poller.lastStartAt, lastSettledAt)) {
    return false;
  }
  const known = new Set(orders.map((order) => order.uuid));
  const arrived = data.orders.some((order) => stage(order.status) === "new" && !known.has(order.uuid));
  if (arrived && !firstLoad) {
    sound.play("bip");
  }
  firstLoad = false;

  orders = data.orders;
  recent = data.recent ?? [];
  renderSoldOutButton(data.soldOutCount ?? 0);
  // Liste ouverte alors qu'une caisse vient de marquer un article : relue
  if (!$("kitchen-soldout-panel").hidden && soldOutPanel.pending === null && data.soldOutCount !== products.filter((product) => product.soldOut).length) {
    loadSoldOut();
  }
  // Un appui en attente sur une commande qui n'est plus à l'écran (annulée…) est abandonné
  const present = new Set([...orders, ...recent].map((order) => order.uuid));
  for (const uuid of queues.keys()) {
    if (!present.has(uuid)) {
      queues.delete(uuid);
    }
  }
  for (const uuid of undoable?.uuids ?? []) {
    if (!present.has(uuid)) {
      dropUndo(uuid);
    }
  }
  render();
  return true;
}

function setOffline(error) {
  const box = $("kitchen-offline");
  if (!error) {
    box.hidden = true;
    box.dataset.since = "";
    return;
  }
  if (!box.dataset.since) {
    box.dataset.since = shortTime(new Date());
  }
  box.textContent = `Connexion au serveur perdue depuis ${box.dataset.since} : les commandes affichées ne sont peut-être plus à jour. Nouvel essai automatique…`;
  box.hidden = false;
}

// --- Appuis : effet immédiat, envoi, annulation ---

/** Un appui sur une commande, ou sur toutes celles d'une table. @param {Array<{order: object, step: object}>} presses */
function press(presses) {
  const now = Date.now();
  if (isDoubleTap(now, lastPressAt)) {
    return;
  }
  lastPressAt = now;
  for (const { order, step } of presses) {
    queues.set(order.uuid, [...(queues.get(order.uuid) ?? []), { ...step, state: "waiting", at: serverNow() }]);
    notices.delete(order.uuid);
  }
  showUndo(presses);
  render();
  for (const { order } of presses) {
    send(order.uuid);
  }
}

function showUndo(presses) {
  hideUndo();
  const [{ step }] = presses;
  undoable = { uuids: presses.map(({ order }) => order.uuid), kind: step.kind, timer: setTimeout(hideUndo, UNDO_SECONDS * 1000) };
  $("kitchen-undo-text").textContent = `${presses.map(({ order }) => order.displayNumber).join(" + ")} · ${presses.length > 1 ? "Parties" : step.label}`;
  $("kitchen-undo").hidden = false;
}

/** Commande refusée par le serveur ou disparue : plus rien à annuler pour elle. */
function dropUndo(uuid) {
  if (!undoable) {
    return;
  }
  undoable.uuids = undoable.uuids.filter((u) => u !== uuid);
  if (undoable.uuids.length === 0) {
    hideUndo();
  }
}

function hideUndo() {
  clearTimeout(undoable?.timer);
  undoable = null;
  $("kitchen-undo").hidden = true;
}

$("kitchen-undo-button").addEventListener("click", () => {
  if (!undoable) {
    return;
  }
  const { uuids, kind } = undoable;
  hideUndo();
  // Le ticket reprend sa place : un second appui au même endroit serait un double appui
  lastPressAt = Date.now();
  for (const uuid of uuids) {
    setQueue(uuid, queueAfterUndo(queues.get(uuid) ?? [], uuid, kind, serverNow()));
  }
  render();
  uuids.forEach(send);
});

function setQueue(uuid, queue) {
  if (queue.length > 0) {
    queues.set(uuid, queue);
  } else {
    queues.delete(uuid);
  }
}

/** Envoie les appuis d'une commande, un par un, dans l'ordre. En échec, ils restent dans la file. */
async function send(uuid) {
  const entry = queues.get(uuid)?.[0];
  if (!entry || entry.state === "sending") {
    return;
  }
  entry.state = "sending";

  try {
    const order = await apiFetch(entry.url, { method: "POST", body: entry.body, timeout: REQUEST_TIMEOUT_MS });
    lastSettledAt = Date.now();
    replaceOrder(order);
    setQueue(uuid, (queues.get(uuid) ?? []).filter((e) => e !== entry));
  } catch (error) {
    if (error instanceof ApiError && (error.status === 401 || error.status === 403)) {
      poller.stop();
      hideUndo();
      refuse(error);
      return;
    }
    if (!(error instanceof ApiError) || isTemporary(error.status)) {
      entry.state = "failed";
      render();
      return; // Renvoyé dès que le serveur répond de nouveau (onSuccess)
    }
    // Refus du serveur (déjà avancée par une autre tablette, annulée, trop tard…) : son état fait foi
    lastSettledAt = Date.now();
    queues.delete(uuid);
    dropUndo(uuid);
    showNotice(uuid, error.message);
    if (error.data?.order) {
      replaceOrder(error.data.order);
    }
  }
  render();
  poller.noteChange();
  poller.poll();
  send(uuid);
}

/** Réponse du serveur pour une commande : elle passe dans la bonne liste, sans attendre l'interrogation. */
function replaceOrder(order) {
  orders = orders.filter((o) => o.uuid !== order.uuid);
  recent = recent.filter((o) => o.uuid !== order.uuid);
  if (order.status === "served") {
    recent.unshift(order);
  } else if (order.status !== "cancelled") {
    orders.push(order);
    orders.sort((a, b) => a.createdAt.localeCompare(b.createdAt));
  }
}

function showNotice(uuid, message) {
  notices.set(uuid, message);
  setTimeout(() => {
    if (notices.get(uuid) === message) {
      notices.delete(uuid);
      render();
    }
  }, 8000);
}

// --- Affichage ---

function render() {
  const now = serverNow();
  const shown = project(orders, recent, queues);
  const toAnnounce = shown.orders.filter((order) => stage(order.status) === "new");
  const announced = shown.orders.filter((order) => stage(order.status) === "announced");
  // Une 304 ne renvoie rien : la tablette retire elle-même les commandes parties depuis plus de 15 minutes
  const left = shown.recent.filter((order) => canReturnToPass(order, now) || queues.has(order.uuid));
  const used = new Set();

  // Rien reçu du serveur (hors ligne au démarrage) : ne pas annoncer « aucune commande »
  $("kitchen-todo-title").textContent = `À annoncer (${toAnnounce.length})`;
  sync($("kitchen-todo-tickets"), toAnnounce.map((order) => drawTicket(`todo ${order.uuid}`, [order], shown.orders, now, used)));
  $("kitchen-todo-empty").hidden = firstLoad || toAnnounce.length > 0;

  $("kitchen-announced-title").textContent = `Annoncées (${announced.length})`;
  sync($("kitchen-announced-tickets"), groupByTable(announced).map((group) => drawTicket(`announced ${group[0].tableNumber ?? group[0].uuid}`, group, shown.orders, now, used)));
  $("kitchen-announced-empty").hidden = firstLoad || announced.length > 0;

  $("kitchen-left").hidden = left.length === 0;
  sync($("kitchen-left-list"), left.map((order) => drawLeft(order, used)));

  for (const key of drawn.keys()) {
    if (!used.has(key)) {
      drawn.delete(key);
    }
  }
}

/** Élément redessiné seulement si son contenu a changé : un appui en cours n'est jamais perdu. */
function draw(key, content, used, build) {
  const signature = JSON.stringify(content);
  used.add(key);
  if (drawn.get(key)?.signature !== signature) {
    drawn.set(key, { signature, node: build() });
  }
  return drawn.get(key).node;
}

/** @param {object[]} group une commande, ou toutes les commandes annoncées d'une table */
function drawTicket(key, group, open, now, used) {
  const entries = group.map((order) => ({
    order,
    message: messageFor(order.uuid),
    minutes: minutesSince(order.createdAt, now),
    late: isLate(order, now),
    extra: extraOrderLabel(tableRank(order, open), order.tableNumber),
  }));
  return draw(key, entries, used, () => ticket(entries));
}

function drawLeft(order, used) {
  const message = messageFor(order.uuid);
  return draw(`left ${order.uuid}`, [order, message], used, () => leftRow(order, message));
}

/** Met les éléments dans l'ordre sans toucher à ceux qui sont déjà à leur place. */
function sync(parent, nodes) {
  const wanted = new Set(nodes);
  for (const child of [...parent.children]) {
    if (!wanted.has(child)) {
      child.remove();
    }
  }
  nodes.forEach((node, index) => {
    if (parent.children[index] !== node) {
      parent.insertBefore(node, parent.children[index] ?? null);
    }
  });
}

/** Refus du serveur, ou appui pas encore envoyé. */
function messageFor(uuid) {
  if (queues.get(uuid)?.some((entry) => entry.state === "failed")) {
    return "Pas encore envoyé : connexion perdue. L'envoi se fera tout seul.";
  }
  return notices.get(uuid) ?? null;
}

function ticket(entries) {
  const [{ order: first }] = entries;
  const grouped = entries.length > 1;
  const table = first.tableNumber != null ? `, table ${first.tableNumber}` : "";
  const numbers = entries.map(({ order }) => order.displayNumber).join(", ");

  return el("article", {
    class: ["ticket", statusClass(first.status), entries.some((e) => e.late) ? "late" : ""].filter(Boolean).join(" "),
    attrs: { "aria-label": `${grouped ? "Commandes" : "Commande"} ${numbers}${table}` },
  }, [
    // Plusieurs commandes : la table une seule fois, en tête
    grouped ? delivery(first) : null,
    ...(grouped
      ? entries.map((entry) => el("section", { class: "tk-part", attrs: { "aria-label": `Commande ${entry.order.displayNumber}` } }, orderContent(entry, false)))
      : orderContent(entries[0], true)),
    grouped
      ? pressButton(`Partie · ${entries.length} commandes`, "served", `Partie : commandes ${numbers}${table}`, entries.map(({ order }) => ({ order, step: nextStep(order) })))
      : actionButton(first, nextStep(first)),
  ]);
}

function orderContent({ order, message, minutes, late, extra }, withTable) {
  return [
    el("div", { class: "tk-head" }, [
      el("span", { class: "n num", text: order.displayNumber }),
      el("span", { class: ["t num", late ? "late" : ""].filter(Boolean).join(" "), text: `${minutes} min` }),
    ]),
    // Service à table : table et zone en grand, pour appeler le bon livreur
    withTable && order.tableNumber != null ? delivery(order) : null,
    // Une autre commande de cette table n'est pas encore partie
    extra ? el("p", { class: "tk-extra", text: extra }) : null,
    el("span", { class: `pill ${late ? "late" : statusClass(order.status)}`, text: statusLabel(order) + (late ? " · En retard" : "") }),
    // Remarque du client : texte brut, inséré avec textContent
    order.note ? el("p", { class: "ticket-note", text: order.note, attrs: { "aria-label": `Remarque : ${order.note}` } }) : null,
    el("ul", { class: "kitchen-lines" }, order.kitchenLines.map(kitchenLine)),
    order.counterLines.length
      ? el("p", { class: "counter", text: `${counterTitle(order.tableNumber)} : ${linesSummary(order.counterLines)}` })
      : null,
    message ? el("p", { class: "alert alert-error", attrs: { role: "status" }, text: message }) : null,
  ];
}

function delivery(order) {
  const zone = zoneBadge(order.zone);
  return el("div", { class: ["tk-delivery", zone ? zone.className : ""].filter(Boolean).join(" ") }, [
    el("span", { class: "tk-table num", text: `Table ${order.tableNumber}` }),
    zone ? el("span", { class: "tk-zone", text: zone.label }) : null,
  ]);
}

function kitchenLine(line) {
  return el("li", {}, [
    el("b", { class: "num", text: `${line.quantity} ×` }),
    el("span", { text: line.label }),
    line.components.length
      ? el("small", { text: line.components.map((c) => `${c.quantity} × ${c.label}`).join(", ") })
      : null,
  ]);
}

/** Partie récemment : numéro, table, heure, « Revenu à la passe », et dessous les articles et la remarque. */
function leftRow(order, message) {
  const zone = zoneBadge(order.zone);
  const time = shortTime(order.updatedAt);

  return el("li", { class: "left-row" }, [
    el("span", { class: "left-number num", text: order.displayNumber }),
    order.tableNumber != null
      ? el("span", { class: ["tag", "tag-zone", zone ? zone.className : ""].filter(Boolean).join(" "), text: zone ? `Table ${order.tableNumber} · ${zone.label}` : `Table ${order.tableNumber}` })
      : el("span", { class: "tag", text: "Comptoir" }),
    el("span", { class: "left-time num", text: order.tableNumber != null ? `Partie à ${time}` : `Remise à ${time}` }),
    message ? el("p", { class: "alert alert-error", attrs: { role: "status" }, text: message }) : null,
    actionButton(order, returnStep(order), "btn-small"),
    el("p", { class: "left-lines", text: linesSummary(order.kitchenLines) }),
    order.counterLines.length
      ? el("p", { class: "left-lines left-more", text: `${counterTitle(order.tableNumber)} : ${linesSummary(order.counterLines)}` })
      : null,
    order.note ? el("p", { class: "left-lines left-more", text: `Remarque : ${order.note}` }) : null,
  ]);
}

function actionButton(order, step, extraClass = "") {
  return pressButton(step.label, step.kind, `${step.label} : commande ${order.displayNumber}`, [{ order, step }], extraClass);
}

function pressButton(text, kind, label, presses, extraClass = "") {
  return el("button", {
    class: ["btn", `act-${kind}`, extraClass].filter(Boolean).join(" "),
    text,
    attrs: { type: "button", "aria-label": label },
    on: { click: () => press(presses) },
  });
}

showWelcome();
start();
