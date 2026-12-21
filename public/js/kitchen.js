// Écran Cuisine (la passe) : seul poste qui fait avancer une commande. Mis à jour toutes les
// 3 secondes (2 secondes pendant les 30 secondes qui suivent un changement).
// Deux colonnes : « À annoncer » (bouton « Annoncée », une fois la commande lue aux cuisiniers) et
// « Annoncées » (bouton « Partie » pour une commande à table, quand le plateau part ; « Remise au
// client » au comptoir). En bas, « Parties récemment » (15 minutes) : « Revenu à la passe » remet
// une commande en « Annoncée ».
// Chaque appui agit tout de suite ; un bandeau « Annuler » reste 5 secondes en bas de l'écran.
// Files d'appuis et état affiché : pass-rules.js.

import { apiFetch, ApiError } from "./api.js";
import { getPairing } from "./device-store.js";
import { el } from "./dom.js";
import { canReturnToPass, isLate, minutesSince, shortTime, stage, statusClass, statusLabel } from "./order-status.js";
import { isDoubleTap, isStale, isTemporary, nextStep, project, queueAfterUndo, returnStep, UNDO_SECONDS } from "./pass-rules.js";
import { REQUEST_TIMEOUT_MS } from "./poll-rules.js";
import { Poller } from "./poller.js";
import { keepScreenOn, Sound } from "./screen.js";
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
/** Dernier appui, encore annulable : {uuid, kind, timer}. */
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
  onFatal: (error) => showStatus(error.message, { pairLink: true }),
});

const serverNow = () => Date.now() + clockOffset;

function showStatus(message, { pairLink = false } = {}) {
  $("kitchen-status-text").textContent = message;
  $("kitchen-status-link").hidden = !pairLink;
  $("kitchen-status").hidden = false;
  $("kitchen-main").hidden = true;
}

// --- Démarrage ---

async function start() {
  let pairing = null;
  try {
    pairing = await getPairing();
  } catch {
    showStatus("Ce navigateur ne permet pas d'enregistrer l'appairage. Utilisez Chrome, hors navigation privée.");
    return;
  }
  if (!pairing) {
    showStatus("Cette tablette n'est pas encore appairée.", { pairLink: true });
    return;
  }
  if (pairing.device?.role !== "cuisine") {
    showStatus("Cette tablette n'est pas une tablette cuisine. Ouvrez l'écran prévu pour son rôle.", { pairLink: true });
    return;
  }

  $("kitchen-who").textContent = [pairing.device.name, pairing.device.event?.name].filter(Boolean).join(" · ");
  renderSoundButton(await sound.load());
  $("kitchen-sound").hidden = false;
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
  // Un appui en attente sur une commande qui n'est plus à l'écran (annulée…) est abandonné
  const present = new Set([...orders, ...recent].map((order) => order.uuid));
  for (const uuid of queues.keys()) {
    if (!present.has(uuid)) {
      queues.delete(uuid);
    }
  }
  if (undoable && !present.has(undoable.uuid)) {
    hideUndo();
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

function press(order, step) {
  const now = Date.now();
  if (isDoubleTap(now, lastPressAt)) {
    return;
  }
  lastPressAt = now;
  queues.set(order.uuid, [...(queues.get(order.uuid) ?? []), { ...step, state: "waiting", at: serverNow() }]);
  notices.delete(order.uuid);
  showUndo(order, step);
  render();
  send(order.uuid);
}

function showUndo(order, step) {
  hideUndo();
  undoable = { uuid: order.uuid, kind: step.kind, timer: setTimeout(hideUndo, UNDO_SECONDS * 1000) };
  $("kitchen-undo-text").textContent = `${order.displayNumber} · ${step.label}`;
  $("kitchen-undo").hidden = false;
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
  const { uuid, kind } = undoable;
  hideUndo();
  // Le ticket reprend sa place : un second appui au même endroit serait un double appui
  lastPressAt = Date.now();
  setQueue(uuid, queueAfterUndo(queues.get(uuid) ?? [], uuid, kind, serverNow()));
  render();
  send(uuid);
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
      showStatus(error.message, { pairLink: true });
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
    if (undoable?.uuid === uuid) {
      hideUndo();
    }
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
  sync($("kitchen-todo-tickets"), toAnnounce.map((order) => draw("ticket", order, now, used)));
  $("kitchen-todo-empty").hidden = firstLoad || toAnnounce.length > 0;

  $("kitchen-announced-title").textContent = `Annoncées (${announced.length})`;
  sync($("kitchen-announced-tickets"), announced.map((order) => draw("ticket", order, now, used)));
  $("kitchen-announced-empty").hidden = firstLoad || announced.length > 0;

  $("kitchen-left").hidden = left.length === 0;
  sync($("kitchen-left-list"), left.map((order) => draw("left", order, now, used)));

  for (const key of drawn.keys()) {
    if (!used.has(key)) {
      drawn.delete(key);
    }
  }
}

/** Ticket ou ligne d'une commande, redessiné seulement si son contenu a changé : un appui en cours n'est jamais perdu. */
function draw(place, order, now, used) {
  const message = messageFor(order.uuid);
  const key = `${place} ${order.uuid}`;
  const signature = JSON.stringify([order, message, place === "ticket" ? [minutesSince(order.createdAt, now), isLate(order, now)] : null]);
  used.add(key);
  if (drawn.get(key)?.signature !== signature) {
    drawn.set(key, { signature, node: place === "ticket" ? ticket(order, now, message) : leftRow(order, message) });
  }
  return drawn.get(key).node;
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

function ticket(order, now, message) {
  const minutes = minutesSince(order.createdAt, now);
  const late = isLate(order, now);

  return el("article", {
    class: ["ticket", statusClass(order.status), late ? "late" : ""].filter(Boolean).join(" "),
    attrs: { "aria-label": `Commande ${order.displayNumber}${order.tableNumber != null ? `, table ${order.tableNumber}` : ""}` },
  }, [
    el("div", { class: "tk-head" }, [
      el("span", { class: "n num", text: order.displayNumber }),
      el("span", { class: "t num", text: `${minutes} min` }),
    ]),
    // Service à table : table et zone en grand, pour appeler le bon livreur
    order.tableNumber != null ? delivery(order) : null,
    el("span", { class: `pill ${statusClass(order.status)}`, text: statusLabel(order) + (late ? " · En retard" : "") }),
    // Remarque du client : texte brut, inséré avec textContent
    order.note ? el("p", { class: "ticket-note", text: order.note, attrs: { "aria-label": `Remarque : ${order.note}` } }) : null,
    el("ul", { class: "kitchen-lines" }, order.kitchenLines.map(kitchenLine)),
    order.counterLines.length
      ? el("p", { class: "counter", text: `${counterTitle(order.tableNumber)} : ${order.counterLines.map((l) => `${l.quantity} × ${l.label}`).join(", ")}` })
      : null,
    message ? el("p", { class: "alert alert-error", attrs: { role: "status" }, text: message }) : null,
    actionButton(order, nextStep(order)),
  ]);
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

/** Partie récemment : numéro, table, heure, et « Revenu à la passe ». */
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
  ]);
}

function actionButton(order, step, extraClass = "") {
  return el("button", {
    class: ["btn", `act-${step.kind}`, extraClass].filter(Boolean).join(" "),
    text: step.label,
    attrs: { type: "button", "aria-label": `${step.label} : commande ${order.displayNumber}` },
    on: { click: () => press(order, step) },
  });
}

start();
