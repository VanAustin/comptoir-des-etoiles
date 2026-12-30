// Message bref affiché une fois par l'écran suivant (« Tablette jumelée : Caisse buvette »).

import { getPreference, savePreference } from "./device-store.js";
import { el } from "./dom.js";

const KEY = "welcome";
const VISIBLE_MS = 6000;

/** Message gardé pour l'écran qui s'ouvre ensuite. En cas d'échec : pas de message, rien d'autre ne change. */
export function leaveWelcome(message) {
  return savePreference(KEY, message).catch(() => {});
}

export async function showWelcome() {
  const message = await getPreference(KEY, null).catch(() => null);
  if (!message) {
    return;
  }
  await leaveWelcome(null);
  const box = el("p", { class: "welcome", attrs: { role: "status" } });
  document.body.append(box);
  // Texte posé après l'ajout : les lecteurs d'écran annoncent le changement
  setTimeout(() => { box.textContent = message; }, 50);
  setTimeout(() => box.remove(), VISIBLE_MS);
}
