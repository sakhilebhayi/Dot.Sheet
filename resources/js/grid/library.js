/**
 * The business's library in Dot.Files: the panel beside the sheet. It lists the CSV and Excel files filed there, for
 * the person looking, and hands the one they pick to the same import an uploaded file goes through.
 */
import { deed, make } from './notes';

const sizeOf = (bytes) => {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024).toLocaleString('en-ZA')} KB`;
    return `${(bytes / 1024 / 1024).toLocaleString('en-ZA', { maximumFractionDigits: 1 })} MB`;
};

const dayOf = (iso) => {
    const when = iso ? new Date(iso) : null;
    return when && !Number.isNaN(when.getTime()) ? when.toLocaleDateString('en-ZA', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
};

export class Library {
    /**
     * @param editor what the panel needs from the page: server, importFrom(document), back(), resized(), opening()
     */
    constructor(editor) {
        this.editor = editor;
        const byId = (id) => document.getElementById(id);
        this.panel = byId('library');
        this.list = byId('library-list');
        this.form = byId('library-form');
        this.search = byId('library-search');
        this.state = byId('library-state');
        this.asked = 0;
        this.rows = [];

        byId('library-close').addEventListener('click', () => this.toggle(false));
        this.form.addEventListener('submit', (e) => {
            e.preventDefault();
            this.load();
        });
        this.panel.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') this.toggle(false);
        });
    }

    get closed() {
        return this.panel.hidden;
    }

    toggle(show = this.closed) {
        if (show) this.editor.opening();
        this.panel.hidden = !show;
        this.editor.resized();
        if (!show) {
            this.editor.back();
            return;
        }
        this.load();
        // On a touch screen this would raise the keyboard over what was opened to be read.
        if (!matchMedia('(pointer: coarse)').matches) this.search.focus({ preventScroll: true });
    }

    /** The first page for what is typed, or the next page when `before` is given. */
    async load(before = null) {
        const asked = ++this.asked;
        const query = this.search.value.trim();
        if (before === null) this.rows = [];
        this.state.textContent = 'Looking in Dot.Files.';
        const { ok, status, body } = await this.editor.server.libraryFiles(query, before);
        // A later search, or the panel closing, overtook this answer.
        if (asked !== this.asked || this.closed) return;
        if (!ok) {
            this.state.textContent = body.message || (status === 0 ? 'Lost touch with Dot.Sheet. Check the connection and try again.' : 'Dot.Files did not answer. Try again in a moment.');
            this.draw(null, query);
            return;
        }
        this.state.textContent = '';
        this.rows.push(...body.documents);
        this.draw(body.next_before, query);
    }

    draw(next, query) {
        const items = this.rows.map((file) => this.row(file));
        if (next) {
            const more = make('li', 'notes-none');
            more.append(deed('Show older files', () => this.load(next)));
            items.push(more);
        } else if (items.length === 0 && this.state.textContent === '') {
            items.push(make('li', 'notes-none', query ? `No CSV or Excel file in the library matches “${query}”.` : 'No CSV or Excel files in this business’s library yet. File one in Dot.Files and it shows here.'));
        }
        this.list.replaceChildren(...items);
    }

    row(file) {
        const row = make('li', 'person');
        const who = make('div', 'person-who');
        who.append(make('b', '', file.name), make('span', '', [sizeOf(file.size), dayOf(file.updated_at)].filter(Boolean).join(' · ')));
        who.firstChild.title = file.name;
        row.append(who);
        const deeds = make('div', 'deeds');
        const pick = deed('Import', () => this.editor.importFrom(file));
        pick.setAttribute('aria-label', `Import ${file.name}`);
        deeds.append(pick);
        row.append(deeds);
        return row;
    }
}
