const DEFAULTS = {
    inputSelector: "input[data-type='media']",
    pickUrl: '/media/pick-file/',          // GET {pickUrl}{fid} -> {fid, name, uri, type, size}
    modalPath: '/media/windows',
    modalName: 'media-window',
    modalWidth: 1000,
    modalSelector: "div[modal-name='media-window']",   // used to detect the modal opening/closing
    selectionSelector: '#wertyujhgfdswertyujhgfdwert', // container that holds the checkboxes
    checkboxSelector: '.file-check',
    openTimeout: 15000,                    // give up watching if the modal never appears (ms)
};

function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
}

/**
 * State and DOM for ONE media input. Each input gets its own instance,
 * so several inputs on the same page no longer share state.
 */
class MediaField {
    constructor(library, input) {
        this.library = library;
        this.files = new Map();     // fid (string) -> file object, insertion-ordered
        this.pending = new Set();   // fids currently being fetched

        const { modalPath, modalName, modalWidth } = library.options;

        // Replace the original input with a clone that opens the Drupal modal.
        this.trigger = input.cloneNode(true);
        this.trigger.id = input.id + 'cloned';
        this.trigger.setAttribute('data-dialog-type', 'modal');
        this.trigger.classList.add('use-ajax');
        this.trigger.setAttribute('data-link-system-path', modalPath);
        this.trigger.setAttribute('data-dialog-options', JSON.stringify({
            width: modalWidth,
            options: [{ 'modal-name': modalName }],
        }));
        input.replaceWith(this.trigger);

        // Preview group: hidden fids input + cards row + "add more" button.
        this.group = el('div', 'file-upload-group');
        this.hidden = document.createElement('input');
        this.hidden.type = 'hidden';
        this.hidden.name = input.name + '_media_fids';
        this.hidden.disabled = true; // disabled inputs are not submitted

        const col = el('div', 'attached-preview-col');
        this.row = el('div', 'attached-preview-row');
        col.appendChild(this.row);

        this.addMoreBtn = el('button', 'add-more-files-btn', 'Add more');
        this.addMoreBtn.type = 'button';

        this.group.append(this.hidden, col, this.addMoreBtn);
        this.trigger.after(this.group);

        this.trigger.addEventListener('click', (e) => {
            e.preventDefault();
            this.library.open(this);
        });

        // One delegated listener instead of re-binding buttons every second.
        this.group.addEventListener('click', (e) => {
            const removeBtn = e.target.closest('.remove-file-btn');
            if (removeBtn) {
                e.preventDefault();
                this.remove(removeBtn.dataset.media);
            } else if (e.target.closest('.add-more-files-btn')) {
                e.preventDefault();
                this.trigger.click(); // re-uses the same Drupal ajax handler
            }
        });

        this.#render();
    }

    async add(fid) {
        fid = String(fid);
        if (this.files.has(fid) || this.pending.has(fid)) return; // no duplicate requests
        this.pending.add(fid);
        try {
            const file = await this.library.fetchFile(fid);
            if (!this.pending.has(fid)) return; // removed/unchecked while loading
            this.files.set(fid, file);
            this.row.appendChild(this.#buildCard(fid, file));
            this.#render();
        } catch (err) {
            console.error(`MediaImageLibrary: could not load file ${fid}`, err);
        } finally {
            this.pending.delete(fid);
        }
    }

    remove(fid) {
        fid = String(fid);
        this.pending.delete(fid);
        if (this.files.delete(fid)) {
            this.row.querySelector(`[data-fid="${CSS.escape(fid)}"]`)?.remove();
            this.#render();
        }
    }

    #buildCard(fid, file) {
        const card = el('div', 'attached-card');
        card.dataset.fid = fid;

        const btn = el('button', 'remove-file-btn', '\u00d7');
        btn.type = 'button';
        btn.title = 'Remove file';
        btn.dataset.media = fid;
        card.appendChild(btn);

        const [major, minor = ''] = String(file.type || '').split('/');
        if (major === 'image') {
            const img = el('img', 'attached-thumb');
            img.src = file.uri;
            img.alt = file.name ?? '';
            card.appendChild(img);
        } else {
            card.appendChild(el('div', 'attached-icon', minor));
        }

        const meta = el('div', 'attached-meta');
        meta.append(
            el('span', 'attached-name', file.name ?? ''),
            el('span', 'attached-size', file.size ?? ''),
        );
        card.appendChild(meta);
        return card;
    }

    #render() {
        const hasFiles = this.files.size > 0;
        this.group.style.display = hasFiles ? '' : 'none';
        this.trigger.style.display = hasFiles ? 'none' : '';
        this.hidden.disabled = !hasFiles;
        this.hidden.value = JSON.stringify([...this.files.keys()]);
    }
}

export class MediaImageLibrary {
    #active = null;
    #observer = null;
    #giveUpTimer = null;

    /**
     * @param {ParentNode} root     element/document containing the media inputs
     * @param {object}     options  overrides for DEFAULTS
     */
    constructor(root = document, options = {}) {
        this.root = root;
        this.options = { ...DEFAULTS, ...options };
        this.fields = [...root.querySelectorAll(this.options.inputSelector)]
            .map((input) => new MediaField(this, input));

        document.addEventListener('change', this.#onChange);
    }

    /** Tear down listeners (useful for SPA-style re-renders). */
    destroy() {
        document.removeEventListener('change', this.#onChange);
        this.#stopWatching();
    }

    async fetchFile(fid) {
        const res = await fetch(this.options.pickUrl + encodeURIComponent(fid), {
            headers: { Accept: 'application/json' },
        });
        if (!res.ok) throw new Error(`HTTP ${res.status}`);
        const data = await res.json();
        if (!data?.fid) throw new Error('Unexpected response');
        return data;
    }

    /** Called by a field when its trigger is clicked: watch the modal for that field. */
    open(field) {
        this.#stopWatching();
        this.#active = field;

        let seen = false;
        const check = () => {
            if (document.querySelector(this.options.modalSelector)) {
                seen = true;
                this.#syncChecked(field); // pick up boxes that are already checked / loaded late
            } else if (seen) {
                this.#stopWatching();     // modal closed
            }
        };

        // Event-driven replacements for the three setIntervals.
        this.#observer = new MutationObserver(check);
        this.#observer.observe(document.body, { childList: true, subtree: true });
        this.#giveUpTimer = setTimeout(() => {
            if (!seen) this.#stopWatching(); // modal never opened (e.g. ajax error)
        }, this.options.openTimeout);
    }

    #stopWatching() {
        this.#observer?.disconnect();
        this.#observer = null;
        clearTimeout(this.#giveUpTimer);
        this.#giveUpTimer = null;
        this.#active = null;
    }

    #syncChecked(field) {
        const { selectionSelector, checkboxSelector } = this.options;
        document.querySelector(selectionSelector)
            ?.querySelectorAll(`${checkboxSelector}:checked`)
            .forEach((box) => field.add(box.value));
    }

    // Checking adds a file, unchecking removes it, while the modal is open.
    #onChange = (e) => {
        const field = this.#active;
        const box = e.target;
        const { selectionSelector, checkboxSelector } = this.options;
        if (!field || !(box instanceof HTMLInputElement)) return;
        if (!box.matches(checkboxSelector) || !box.closest(selectionSelector)) return;

        if (box.checked) field.add(box.value);
        else field.remove(box.value);
    };
}