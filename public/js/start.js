// Accueil et /demarrer (application installée) : chaque tablette va droit à l'écran de son rôle,
// même sans réseau ; une tablette non jumelée va à la page de jumelage.

import { getPairing } from "./device-store.js";
import { entryUrl } from "./entry-rules.js";

const urls = document.getElementById("start").dataset;
// Stockage indisponible : la page de jumelage l'explique
const pairing = await getPairing().catch(() => null);
window.location.replace(entryUrl(pairing, urls));
