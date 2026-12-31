// Écran Arrivées : numéros en préparation (lus aux cuisiniers), lus de loin, mis à jour toutes les
// 3 secondes (2 secondes pendant les 30 secondes qui suivent un changement).
// Aucun numéro n'y est dit prêt : la passe appelle les clients à voix haute.

import { getPairing, markEventClosed, markRefused } from "./device-store.js";
import { isEventClosed, isWaiting } from "./entry-rules.js";
import { el } from "./dom.js";
import { Poller } from "./poller.js";
import { keepScreenOn } from "./screen.js";
import { showWelcome } from "./welcome.js";

const $ = (id) => document.getElementById(id);

let preparing = [];
let firstLoad = true;

const poller = new Poller("/api/board", {
  kind: "board",
  onData: receive,
  onSuccess: () => { $("arrivals-offline").hidden = true; },
  onError: () => { $("arrivals-offline").hidden = false; },
  onFatal: refuse,
});

function showStatus(message, { pairLink = false } = {}) {
  document.documentElement.classList.remove("arrivals-started");
  $("arrivals-status-text").textContent = message;
  $("arrivals-status-link").hidden = !pairLink;
  $("arrivals-status").hidden = false;
  $("arrivals-start").hidden = true;
  $("arrivals-board").hidden = true;
}

/** 401 : tablette plus jumelée, retour à la page de jumelage. Événement pas actif : écran d'attente. Autre 403 : rôle refusé, expliqué ici. */
async function refuse(error) {
  if (error.status === 401) {
    await markRefused(error.message).catch(() => {});
    window.location.replace($("arrivals-status-link").href);
    return;
  }
  if (isEventClosed(error)) {
    await markEventClosed().catch(() => {});
    window.location.replace($("arrivals-status").dataset.waitingUrl);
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
    window.location.replace($("arrivals-status-link").href);
    return;
  }
  if (isWaiting(pairing.device)) {
    window.location.replace($("arrivals-status").dataset.waitingUrl);
    return;
  }
  if (pairing.device?.role !== "affichage") {
    showStatus("Cette tablette n'est pas une tablette d'affichage. Ouvrez l'écran prévu pour son rôle.", { pairLink: true });
    return;
  }

  $("arrivals-who").textContent = [pairing.device.name, pairing.device.event?.name].filter(Boolean).join(" · ");
  $("arrivals-status").hidden = true;
  $("arrivals-start").hidden = false;
}

$("arrivals-start-button").addEventListener("click", () => {
  // Plein écran : refusé sans conséquence (navigateur, réglages)
  document.documentElement.requestFullscreen?.().catch(() => {});
  keepScreenOn();
  document.documentElement.classList.add("arrivals-started");
  $("arrivals-start").hidden = true;
  $("arrivals-board").hidden = false;
  render();
  poller.start();
});

function receive(data) {
  firstLoad = false;
  preparing = data.preparing;
  render();
}

function render() {
  $("arrivals-prep").replaceChildren(...preparing.map((number) => el("span", { class: "num", text: number })));
  // Rien reçu du serveur (hors ligne au démarrage) : ne pas annoncer « aucune commande »
  $("arrivals-prep-none").hidden = firstLoad || preparing.length > 0;
}

showWelcome();
start();
