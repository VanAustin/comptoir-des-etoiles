// Écran Arrivées : numéros en préparation (lus aux cuisiniers), lus de loin, mis à jour toutes les
// 3 secondes (2 secondes pendant les 30 secondes qui suivent un changement).
// Aucun numéro n'y est dit prêt : la passe appelle les clients à voix haute.

import { getPairing } from "./device-store.js";
import { el } from "./dom.js";
import { Poller } from "./poller.js";
import { keepScreenOn } from "./screen.js";

const $ = (id) => document.getElementById(id);

let preparing = [];
let firstLoad = true;

const poller = new Poller("/api/board", {
  kind: "board",
  onData: receive,
  onSuccess: () => { $("arrivals-offline").hidden = true; },
  onError: () => { $("arrivals-offline").hidden = false; },
  onFatal: (error) => showStatus(error.message, { pairLink: true }),
});

function showStatus(message, { pairLink = false } = {}) {
  document.documentElement.classList.remove("arrivals-started");
  $("arrivals-status-text").textContent = message;
  $("arrivals-status-link").hidden = !pairLink;
  $("arrivals-status").hidden = false;
  $("arrivals-start").hidden = true;
  $("arrivals-board").hidden = true;
}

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

start();
