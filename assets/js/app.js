
const API_URL = 'api.php';


const searchInput = document.getElementById('search-input');
const btnNewNote = document.getElementById('btn-new-note');
const statusMessage = document.getElementById('status-message');
const notesList = document.getElementById('notes-list');
const noteForm = document.getElementById('note-form');
const noteIdInput = document.getElementById('note-id');
const noteTitleInput = document.getElementById('note-title');
const noteContentInput = document.getElementById('note-content');
const noteUpdated = document.getElementById('note-updated');
const btnDeleteNote = document.getElementById('btn-delete-note');


let notes = [];        // notes clés API
let currentId = null;  // id de la note ouverte (null = nouvelle note)
let statusTimer = null;


function showStatus(message, type) {
  statusMessage.textContent = message;
  statusMessage.classList.remove('hidden', 'error', 'success');
  if (type) {
    statusMessage.classList.add(type);
  }
  clearTimeout(statusTimer);
  statusTimer = setTimeout(hideStatus, 3000);
}

function hideStatus() {
  statusMessage.textContent = '';
  statusMessage.classList.add('hidden');
  statusMessage.classList.remove('error', 'success');
}

// ---------- 4. Appel à l'API ----------
async function apiRequest(url, options = {}) {
  const response = await fetch(url, {
    headers: { 'Content-Type': 'application/json' },
    ...options,
  });

  let data;
  try {
    data = await response.json();
  } catch (e) {
    throw new Error('Réponse invalide du serveur.');
  }

  if (!response.ok) {
    throw new Error(data && data.error ? data.error : 'Erreur serveur (' + response.status + ').');
  }
  return data;
}

async function loadNotes() {
  try {
    notes = await apiRequest(API_URL);
    renderNotes();
  } catch (error) {
    showStatus(error.message, 'error');
  }
}

// ---------- 5. Affichage de la liste ----------
function renderNotes() {
  const term = searchInput.value.trim().toLowerCase();

  const visibleNotes = notes.filter(function (note) {
    return (
      note.title.toLowerCase().includes(term) ||
      note.content.toLowerCase().includes(term)
    );
  });

  notesList.textContent = ''; // vide la liste

  if (visibleNotes.length === 0) {
    const empty = document.createElement('li');
    empty.textContent = term ? 'Aucun résultat.' : 'Aucune note pour le moment.';
    notesList.appendChild(empty);
    return;
  }

  visibleNotes.forEach(function (note) {
    const li = document.createElement('li');
    li.dataset.id = note.id;
    li.classList.toggle('active', note.id === currentId);

    const title = document.createElement('div');
    title.className = 'note-item-title';
    title.textContent = note.title;

    const preview = document.createElement('div');
    preview.className = 'note-item-preview';
    preview.textContent = note.content;

    const date = document.createElement('div');
    date.className = 'note-item-date';
    date.textContent = note.updatedAt;

    li.append(title, preview, date);
    notesList.appendChild(li);
  });
}

// ---------- 6. L'éditeur ----------
function fillEditor(note) {
  currentId = note.id;
  noteIdInput.value = note.id;
  noteTitleInput.value = note.title;
  noteContentInput.value = note.content;
  noteUpdated.textContent = 'Modifiée le ' + note.updatedAt;
  btnDeleteNote.classList.remove('hidden');
  renderNotes();
}

function clearEditor() {
  currentId = null;
  noteForm.reset();
  noteIdInput.value = '';
  noteUpdated.textContent = '';
  btnDeleteNote.classList.add('hidden');
  renderNotes();
  noteTitleInput.focus();
}

// ---------- 7. Les actions ----------
async function saveNote(event) {
  event.preventDefault();

  const title = noteTitleInput.value.trim();
  const content = noteContentInput.value;

  if (title === '') {
    showStatus('Le titre est obligatoire.', 'error');
    return;
  }

  // On envoie uniquement les clés du contrat JSON
  const body = JSON.stringify({ title: title, content: content });

  try {
    let saved;
    if (currentId === null) {
      saved = await apiRequest(API_URL, { method: 'POST', body: body });
    } else {
      saved = await apiRequest(API_URL + '?id=' + encodeURIComponent(currentId), {
        method: 'PUT',
        body: body,
      });
      notes = notes.filter(function (n) { return n.id !== currentId; });
    }
    notes.unshift(saved); // l'API met la note en premier aussi
    fillEditor(saved);
    showStatus('Note enregistrée.', 'success');
  } catch (error) {
    showStatus(error.message, 'error');
  }
}

async function deleteNote() {
  if (currentId === null) return;
  if (!confirm('Supprimer cette note ?')) return;

  try {
    await apiRequest(API_URL + '?id=' + encodeURIComponent(currentId), {
      method: 'DELETE',
    });
    notes = notes.filter(function (n) { return n.id !== currentId; });
    clearEditor();
    showStatus('Note supprimée.', 'success');
  } catch (error) {
    showStatus(error.message, 'error');
  }
}

function onListClick(event) {
  const li = event.target.closest('li');
  if (!li || !li.dataset.id) return;

  const note = notes.find(function (n) { return n.id === li.dataset.id; });
  if (note) {
    fillEditor(note);
  }
}

// ---------- 8. Branchement des événements ----------
noteForm.addEventListener('submit', saveNote);
btnNewNote.addEventListener('click', clearEditor);
btnDeleteNote.addEventListener('click', deleteNote);
notesList.addEventListener('click', onListClick);
searchInput.addEventListener('input', renderNotes);

// ---------- 9. Démarrage ----------
loadNotes();