// Écran Cuisine (la passe) : seul poste qui fait avancer une commande. Mis à jour toutes les
// 3 secondes (2 secondes pendant les 30 secondes qui suivent un changement).
// Deux colonnes : « À annoncer » (bouton « Annoncée », une fois la commande lue aux cuisiniers) et
// « Annoncées » (bouton « Partie » pour une commande à table, quand le plateau part ; « Remise au
// client » au comptoir). En bas, « Parties récemment » (15 minutes) : « Revenu à la passe » remet
// une commande en « Annoncée ».
// Chaque appui part après 5 secondes, le temps de l'annuler.

import { apiFetch, ApiError } from "./api.js";
import { getPairing } from "./device-store.js";
import { el } from "./dom.js";
import { canReturnToPass, handOverAction, isLate, minutesSince, shortTime, stage, statusClass, statusLabel } from "./order-status.js";
import { Poller } from "./poller.js";
import { keepScreenOn, Sound } from "./screen.js";
import { counterTitle, zoneBadge } from "./table-rules.js";

const UNDO_SECONDS = 5;

const $ = (id) => document.getElementById(id);

/** Commandes en cours telles que le serveur les a renvoyées, de la plus ancienne à la plus récente. */
let orders = [];
/** Commandes parties depuis moins de 15 minutes, la plus récente en premier. */
let recent = [];
/** Écart entre l'heure du serveur et celle de la tablette, en millisecondes. */
let clockOffset = 0;
let firstLoad = true;
/**
 * Appuis en attente, par UUID de commande :
 * {kind, url, body, label, deadline, timer, sending, error}.
 */
const pending = new Map();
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
  const known = new Set(orders.map((order) => order.uuid));
  const arrived = data.orders.some((order) => stage(order.status) === "new" && !known.has(order.uuid));
  if (arrived && !firstLoad) {
    sound.play("bip");
  }
  firstLoad = false;

  orders = data.orders;
  recent = data.recent ?? [];
  // Un appui en attente sur une commande qui n'est plus à l'écran (annulée…) est abandonné
  for (const uuid of pending.keys()) {
    if (!findOrder(uuid)) {
      cancelPending(uuid);
    }
  }
  render();
}

function findOrder(uuid) {
  return orders.find((o) => o.uuid === uuid) ?? recent.find((o) => o.uuid === uuid) ?? null;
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

// --- Appuis avec délai d'annulation ---

/** Prochaine étape d'une commande : « Annoncée », puis « Partie » ou « Remise au client ». */
function nextStep(order) {
  if (stage(order.status) === "announced") {
    return { kind: "served", url: `/api/orders/${order.uuid}/status`, body: { status: "served" }, label: handOverAction(order) };
  }
  return { kind: "announced", url: `/api/orders/${order.uuid}/status`, body: { status: "announced" }, label: "Annoncée" };
}

/** Plateau revenu à la passe : la commande partie redevient « Annoncée ». */
function returnStep(order) {
  return { kind: "return", url: `/api/orders/${order.uuid}/return`, body: null, label: "Revenu à la passe" };
}

function press(order, step) {
  const entry = { ...step, deadline: Date.now() + UNDO_SECONDS * 1000, timer: null, sending: false, error: null };
  entry.timer = setInterval(() => {
    if (Date.now() >= entry.deadline) {
      clearInterval(entry.timer);
      send(order.uuid);
    } else {
      updateCountdowns();
    }
  }, 250);
  pending.set(order.uuid, entry);
  notices.delete(order.uuid);
  render();
}

function cancelPending(uuid) {
  const entry = pending.get(uuid);
  if (entry && !entry.sending) {
    clearInterval(entry.timer);
    pending.delete(uuid);
  }
}

async function send(uuid) {
  const entry = pending.get(uuid);
  if (!entry || entry.sending) {
    return;
  }
  entry.sending = true;
  entry.error = null;
  render();

  try {
    const order = await apiFetch(entry.url, { method: "POST", ...(entry.body ? { body: entry.body } : {}) });
    pending.delete(uuid);
    replaceOrder(order);
  } catch (error) {
    entry.sending = false;
    if (error instanceof ApiError && (error.status === 401 || error.status === 403)) {
      poller.stop();
      showStatus(error.message, { pairLink: true });
      return;
    }
    if (error instanceof ApiError && error.status !== 0 && error.status < 500) {
      // Refus du serveur (déjà avancée par une autre tablette, annulée, partie depuis trop longtemps…)
      pending.delete(uuid);
      showNotice(uuid, error.message);
      if (error.data?.order) {
        replaceOrder(error.data.order);
      }
    } else {
      entry.error = "Pas envoyé : la connexion au serveur a échoué.";
    }
  }
  render();
  poller.noteChange();
  poller.poll();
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
  // Classement selon l'état connu du serveur : un ticket ne change pas de colonne pendant le délai d'annulation
  const toAnnounce = orders.filter((order) => stage(order.status) === "new");
  const announced = orders.filter((order) => stage(order.status) === "announced");
  // Une 304 ne renvoie rien : la tablette retire elle-même les commandes parties depuis plus de 15 minutes
  const left = recent.filter((order) => canReturnToPass(order, now) || pending.has(order.uuid));

  // Rien reçu du serveur (hors ligne au démarrage) : ne pas annoncer « aucune commande »
  $("kitchen-todo-title").textContent = `À annoncer (${toAnnounce.length})`;
  $("kitchen-todo-tickets").replaceChildren(...toAnnounce.map((order) => ticket(order, now)));
  $("kitchen-todo-empty").hidden = firstLoad || toAnnounce.length > 0;

  $("kitchen-announced-title").textContent = `Annoncées (${announced.length})`;
  $("kitchen-announced-tickets").replaceChildren(...announced.map((order) => ticket(order, now)));
  $("kitchen-announced-empty").hidden = firstLoad || announced.length > 0;

  $("kitchen-left").hidden = left.length === 0;
  $("kitchen-left-list").replaceChildren(...left.map((order) => leftRow(order)));
}

function ticket(order, now) {
  const entry = pending.get(order.uuid);
  const minutes = minutesSince(order.createdAt, now);
  const late = isLate(order, now);
  const notice = notices.get(order.uuid);

  return el("article", {
    class: ["ticket", statusClass(order.status), late ? "late" : "", entry ? "pending" : ""].filter(Boolean).join(" "),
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
    notice ? el("p", { class: "alert alert-error", attrs: { role: "status" }, text: notice }) : null,
    entry ? pendingActions(order, entry) : actionButton(order, nextStep(order)),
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
function leftRow(order) {
  const entry = pending.get(order.uuid);
  const notice = notices.get(order.uuid);
  const zone = zoneBadge(order.zone);
  const time = shortTime(order.updatedAt);

  return el("li", { class: "left-row" }, [
    el("span", { class: "left-number num", text: order.displayNumber }),
    order.tableNumber != null
      ? el("span", { class: ["tag", "tag-zone", zone ? zone.className : ""].filter(Boolean).join(" "), text: zone ? `Table ${order.tableNumber} · ${zone.label}` : `Table ${order.tableNumber}` })
      : el("span", { class: "tag", text: "Comptoir" }),
    el("span", { class: "left-time num", text: order.tableNumber != null ? `Partie à ${time}` : `Remise à ${time}` }),
    notice ? el("p", { class: "alert alert-error", attrs: { role: "status" }, text: notice }) : null,
    entry ? pendingActions(order, entry) : actionButton(order, returnStep(order), "btn-small"),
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

function countdownText(entry) {
  const seconds = Math.max(1, Math.ceil((entry.deadline - Date.now()) / 1000));
  return `« ${entry.label} » envoyé dans ${seconds} s`;
}

/** Décompte mis à jour sur place : redessiner le ticket ferait perdre un appui sur « Annuler ». */
function updateCountdowns() {
  for (const element of document.querySelectorAll("[data-countdown]")) {
    const entry = pending.get(element.dataset.countdown);
    if (entry) {
      element.textContent = countdownText(entry);
    }
  }
}

function pendingActions(order, entry) {
  let message;
  if (entry.sending) {
    message = "Envoi…";
  } else if (entry.error) {
    message = entry.error;
  } else {
    message = countdownText(entry);
  }

  return el("div", { class: "pending-actions" }, [
    el("p", {
      class: entry.error ? "alert alert-error" : "countdown",
      attrs: { role: "status", "data-countdown": entry.sending || entry.error ? null : order.uuid },
      text: message,
    }),
    el("div", { class: "row" }, [
      el("button", {
        class: "btn",
        text: "Annuler",
        attrs: { type: "button", disabled: entry.sending, "aria-label": `Annuler l'appui sur la commande ${order.displayNumber}` },
        on: { click: () => { cancelPending(order.uuid); render(); } },
      }),
      entry.error
        ? el("button", { class: "btn", text: "Réessayer", attrs: { type: "button" }, on: { click: () => send(order.uuid) } })
        : null,
    ]),
  ]);
}

start();
