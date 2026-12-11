interface NodeOption {
    slug: string;
    title: string;
    type: string;
    draft: boolean;
    editUrl: string;
}

interface Binding {
    raw: string;
    kind: string;
    payload: string;
    label: string | null;
}

interface Vocabulary {
    identifier: string;
    version: string;
    types: Record<string, {
        shapes: string[];
        attributes: Record<string, {required: boolean; repeatable: boolean; values: string[] | null}>;
    }>;
    relationshipTypes: string[];
}

interface EditorFields {
    element: (selector: string) => HTMLElement;
    button: (selector: string) => HTMLButtonElement;
    input: (selector: string) => HTMLInputElement;
    select: (selector: string) => HTMLSelectElement;
}

function bindingAt(source: string, offset: number, vocabulary: Vocabulary): Binding | null {
    const match = /^@([a-z][a-z0-9-]{2,63})\[([^\]\r\n]+)\]/.exec(source.slice(offset));
    if (!match || !Object.hasOwn(vocabulary.types, match[1])) return null;
    const definition = vocabulary.types[match[1]];
    const payload = match[2].trim();
    const shape = /^[a-z](?:[a-z0-9]|-(?=[a-z0-9])){2,63}$/.test(payload) ? "shorthand" : "attribute_list";
    if (!definition.shapes.includes(shape)) return null;
    if (shape === "attribute_list") {
        const seen = new Set<string>();
        const parts = payload.match(/(?:[^",]|"[^"]*")+/g) ?? [];
        for (const part of parts) {
            const assignment = /^([a-z][a-z0-9-]*)\s*:\s*(.+)$/.exec(part.trim());
            if (!assignment || !Object.hasOwn(definition.attributes, assignment[1])) return null;
            const attribute = definition.attributes[assignment[1]];
            if (!attribute.repeatable && seen.has(assignment[1])) return null;
            if (attribute.values && !attribute.values.includes(assignment[2].replace(/^"(.*)"$/, "$1"))) return null;
            seen.add(assignment[1]);
        }
        if (Object.entries(definition.attributes).some(([key, value]) => value.required && !seen.has(key))) return null;
    }

    let end = offset + match[0].length;
    let label: string | null = null;
    if (source[end] === "(") {
        const start = ++end;
        let depth = 1;
        while (end < source.length && depth > 0) {
            if (source[end] === "(") depth++;
            if (source[end] === ")") depth--;
            if (depth > 0) end++;
        }
        if (depth !== 0) return null;
        label = source.slice(start, end++);
    }

    return {raw: source.slice(offset, end), kind: match[1], payload: match[2], label};
}

function bindingChip(binding: Binding): HTMLButtonElement {
    const chip = document.createElement("button");
    chip.type = "button";
    chip.className = "editor-binding";
    chip.contentEditable = "false";
    chip.dataset.binding = binding.raw;
    chip.textContent = binding.label ?? binding.payload;
    chip.setAttribute("aria-label", `Edit binding: ${chip.textContent}`);
    chip.title = `${binding.kind}: ${binding.payload}`;

    return chip;
}

function renderInline(source: string, parent: HTMLElement, vocabulary: Vocabulary): void {
    let plain = "";
    const flush = () => {
        if (plain !== "") parent.append(document.createTextNode(plain));
        plain = "";
    };
    for (let cursor = 0; cursor < source.length;) {
        if (source[cursor] === "\\" && cursor + 1 < source.length) {
            plain += source.slice(cursor, cursor + 2);
            cursor += 2;
            continue;
        }
        const binding = source[cursor] === "@" ? bindingAt(source, cursor, vocabulary) : null;
        const inline = binding === null
            ? /^(\*\*|__|\*|_|\x60)([^\r\n]+?)\1/.exec(source.slice(cursor))
            : null;
        const link = binding === null && inline === null && source[cursor] === "["
            ? /^\[([^\]]+)\]\(([^()\s]+)\)/.exec(source.slice(cursor))
            : null;
        if (binding !== null) {
            flush();
            parent.append(bindingChip(binding));
            cursor += binding.raw.length;
        } else if (inline !== null) {
            flush();
            const marker = inline[1];
            const formatted = document.createElement(marker === "`" ? "code" : marker.length === 2 ? "strong" : "em");
            formatted.dataset.marker = marker;
            formatted.textContent = inline[2];
            parent.append(formatted);
            cursor += inline[0].length;
        } else if (link !== null) {
            flush();
            const label = document.createElement("span");
            label.className = "editor-link";
            label.dataset.destination = link[2];
            label.textContent = link[1];
            parent.append(label);
            cursor += link[0].length;
        } else {
            plain += source[cursor++];
        }
    }
    flush();
}

function markdownFor(node: Node): string {
    if (node.nodeType === Node.TEXT_NODE) return node.textContent ?? "";
    if (!(node instanceof HTMLElement)) return "";
    if (node.dataset.binding !== undefined) return node.dataset.binding;
    if (node.tagName === "BR") return node.dataset.placeholder !== undefined ? "" : "\n";
    const content = Array.from(node.childNodes, markdownFor).join("");
    const marker = node.dataset.marker;
    if (marker !== undefined) return content === "" ? "" : marker + content + marker;
    if (node.dataset.destination !== undefined) return `[${content}](${node.dataset.destination})`;

    return content;
}

class WikiEditor extends HTMLElement {
    private surface!: HTMLElement;
    private source!: HTMLTextAreaElement;
    private dialog!: HTMLDialogElement;
    private fields!: EditorFields;
    private vocabulary!: Vocabulary;
    private activeView: "visual" | "markdown" = "visual";
    private selection: Range | null = null;
    private chosenChip: HTMLButtonElement | null = null;
    private controls = new AbortController();

    connectedCallback(): void {
        if (this.surface) return;
        this.vocabulary = JSON.parse(this.dataset.vocabulary ?? "") as Vocabulary;
        this.surface = this.required<HTMLElement>("[data-surface]");
        this.source = this.required<HTMLTextAreaElement>("#markdown");
        this.dialog = this.required<HTMLDialogElement>("[data-binder]");
        this.fields = {
            element: selector => this.required<HTMLElement>(selector),
            button: selector => this.required<HTMLButtonElement>(selector),
            input: selector => this.required<HTMLInputElement>(selector),
            select: selector => this.required<HTMLSelectElement>(selector),
        };

        const options = {signal: this.controls.signal};
        this.render(this.source.value);
        this.fields.element("[data-enhancement]").hidden = false;
        this.show("visual");
        document.addEventListener("selectionchange", () => this.captureSelection(), options);
        this.addEventListener("click", event => this.activate(event), options);
        this.addEventListener("change", event => {
            if (event.target === this.fields.select("[data-kind]") || event.target === this.fields.select("[data-predicate]")) {
                this.updatePicker();
            }
        }, options);
        this.surface.addEventListener("beforeinput", event => {
            if (event.inputType === "insertParagraph" || event.inputType === "insertLineBreak") {
                event.preventDefault();
                this.insertLines(["", ""]);
            }
        }, options);
        this.surface.addEventListener("keydown", event => {
            if (event.key === "Backspace") this.mergeAtStart(event);
        }, options);
        this.surface.addEventListener("paste", event => {
            event.preventDefault();
            this.insertLines((event.clipboardData?.getData("text/plain") ?? "").split(/\r?\n/));
        }, options);
        this.surface.addEventListener("drop", event => event.preventDefault(), options);
        this.surface.addEventListener("input", () => this.sync(), options);
        const form = this.closest("form");
        form?.addEventListener("submit", () => this.sync(), options);
        form?.querySelectorAll<HTMLButtonElement>("[data-suggestions-action]").forEach(button => {
            button.disabled = false;
            button.addEventListener("click", () => {
                const action = button.dataset.suggestionsAction;
                const url = button.dataset.suggestionsUrl;
                if (!action || !url) return;

                // The AI action becomes a submitter only for this explicit activation.
                const submitter = document.createElement("button");
                submitter.type = "submit";
                submitter.hidden = true;
                submitter.name = "action";
                submitter.value = action;
                submitter.formAction = url;
                form.append(submitter);
                try {
                    form.requestSubmit(submitter);
                } finally {
                    submitter.remove();
                }
            }, options);
        });
        this.fields.input("[data-node-title]").addEventListener("input", () => {
            const slug = this.fields.input("[data-node-slug]");
            if (!slug.dataset.manual) slug.value = this.slugify(this.fields.input("[data-node-title]").value);
        }, options);
        this.fields.input("[data-node-slug]").addEventListener("input", event => {
            (event.currentTarget as HTMLInputElement).dataset.manual = "yes";
        }, options);
    }

    disconnectedCallback(): void {
        this.controls.abort();
    }

    private required<T extends Element>(selector: string): T {
        const element = this.querySelector<T>(selector);
        if (!element) throw new Error(`Missing editor element: ${selector}`);

        return element;
    }

    private render(source: string): void {
        let fence: string | null = null;
        const lines = source.split(/\r?\n/).map(text => {
            const opening = /^\s{0,3}(`{3,}|~{3,})/.exec(text);
            const raw = fence !== null || opening !== null || /^(?: {4}|\t|\s*>|\s*[-+*]\s|\s*\d+[.)]\s|\s*<|\s*\||\s*[-=]{3,}\s*$)/.test(text);
            if (opening !== null) {
                if (fence === null) fence = opening[1];
                else if (opening[1][0] === fence[0] && opening[1].length >= fence.length) fence = null;
            }
            return this.makeLine(text, raw);
        });
        this.surface.replaceChildren(...lines);
        this.selection = null;
    }

    private makeLine(text: string, raw = false): HTMLElement {
        const line = document.createElement("div");
        line.dataset.editorLine = "";
        if (raw) {
            line.dataset.rawLine = "";
            line.textContent = text;
        } else {
            const heading = /^(#{1,6})([ \t]+)(.*)$/.exec(text);
            if (heading !== null) {
                line.dataset.prefix = heading[1] + heading[2];
                line.dataset.heading = String(heading[1].length);
                text = heading[3];
            }
            renderInline(text, line, this.vocabulary);
        }
        this.ensurePlaceholder(line);

        return line;
    }

    private ensurePlaceholder(line: HTMLElement): void {
        if (line.childNodes.length > 0) return;
        const placeholder = document.createElement("br");
        placeholder.dataset.placeholder = "";
        line.append(placeholder);
    }

    private show(view: "visual" | "markdown"): void {
        if (this.activeView === "visual" && view === "markdown") this.sync();
        if (this.activeView === "markdown" && view === "visual") this.render(this.source.value);
        this.activeView = view;
        this.querySelectorAll<HTMLButtonElement>("[data-view]").forEach(button => {
            button.setAttribute("aria-pressed", String(button.dataset.view === view));
        });
        this.querySelectorAll<HTMLElement>("[data-visual-tool]").forEach(button => {
            button.hidden = view === "markdown";
        });
        this.fields.element("[data-visual]").hidden = view === "markdown";
        this.fields.element("[data-source]").hidden = view === "visual";
        this.source.required = view === "markdown";
    }

    private sync(): void {
        if (this.activeView !== "visual") return;
        const markdown = Array.from(this.surface.childNodes, child => {
            const prefix = child instanceof HTMLElement ? child.dataset.prefix ?? "" : "";
            return prefix + markdownFor(child);
        }).join("\n");
        this.source.value = markdown;
    }

    private captureSelection(): void {
        const selection = window.getSelection();
        if (selection === null || selection.rangeCount === 0) return;
        const range = selection.getRangeAt(0);
        if (this.surface.contains(range.startContainer) && this.surface.contains(range.endContainer)) {
            this.selection = range.cloneRange();
        }
    }

    private lineFor(node: Node): HTMLElement | null {
        const element = node instanceof Element ? node : node.parentElement;
        return element?.closest<HTMLElement>("[data-editor-line]") ?? null;
    }

    private editableSelection(): {range: Range; line: HTMLElement; lastLine: HTMLElement} | null {
        this.captureSelection();
        const range = this.selection;
        if (range === null || !this.surface.contains(range.startContainer) || !this.surface.contains(range.endContainer)) {
            return null;
        }
        const line = this.lineFor(range.startContainer);
        const lastLine = this.lineFor(range.endContainer);

        return line !== null && lastLine !== null ? {range, line, lastLine} : null;
    }

    private placeCaret(node: Node, after: boolean): void {
        const caret = document.createRange();
        if (node instanceof HTMLElement && node.hasAttribute("data-editor-line")) {
            caret.selectNodeContents(node);
            caret.collapse(!after);
        } else if (after) caret.setStartAfter(node);
        else caret.setStartBefore(node);
        caret.collapse(true);
        this.surface.focus();
        const selection = window.getSelection();
        selection?.removeAllRanges();
        selection?.addRange(caret);
        this.selection = caret.cloneRange();
    }

    private insertLines(parts: string[]): void {
        const selection = this.editableSelection();
        if (selection === null) return;
        const {range, line, lastLine} = selection;
        const tailRange = document.createRange();
        tailRange.selectNodeContents(lastLine);
        tailRange.setStart(range.endContainer, range.endOffset);
        const tail = tailRange.cloneContents();

        const headRange = document.createRange();
        headRange.selectNodeContents(line);
        headRange.setEnd(range.startContainer, range.startOffset);
        const head = headRange.cloneContents();
        if (line !== lastLine) {
            let next = line.nextElementSibling;
            while (next !== null) {
                const sibling = next.nextElementSibling;
                next.remove();
                if (next === lastLine) break;
                next = sibling;
            }
        }
        line.replaceChildren(head);
        let current = line;
        const raw = line.hasAttribute("data-raw-line");
        for (const [index, part] of parts.entries()) {
            if (index > 0) {
                const next = this.makeLine("", raw);
                current.after(next);
                current = next;
            }
            current.querySelectorAll("[data-placeholder]").forEach(placeholder => placeholder.remove());
            if (part !== "") current.append(document.createTextNode(part));
        }

        const caret = document.createTextNode("");
        current.append(caret, tail);
        this.placeCaret(caret, true);
        this.ensurePlaceholder(line);
        this.sync();
    }

    private mergeAtStart(event: KeyboardEvent): void {
        const selection = this.editableSelection();
        if (selection === null || !selection.range.collapsed) return;
        const {range, line} = selection;
        const prefix = document.createRange();
        prefix.selectNodeContents(line);
        prefix.setEnd(range.startContainer, range.startOffset);
        if (prefix.toString() !== "") return;
        const previous = line.previousElementSibling;
        if (!(previous instanceof HTMLElement)) return;
        event.preventDefault();
        previous.querySelectorAll("[data-placeholder]").forEach(placeholder => placeholder.remove());
        const caret = document.createTextNode("");
        previous.append(caret, ...line.childNodes);
        line.remove();
        this.placeCaret(caret, true);
        this.sync();
    }

    private activate(event: MouseEvent): void {
        const button = event.target instanceof Element ? event.target.closest<HTMLButtonElement>("button") : null;
        if (button === null || !this.contains(button)) return;
        const view = button.dataset.view;
        if (view === "visual" || view === "markdown") {
            this.show(view);
            (view === "visual" ? this.surface : this.source).focus();
        } else if (button.dataset.format) {
            this.format(button.dataset.format);
        } else if (button.hasAttribute("data-open-binder") || button.dataset.binding !== undefined) {
            this.openBinder(button.dataset.binding !== undefined ? button : null);
        } else if (button.hasAttribute("data-insert-binding")) {
            this.insertBinding();
        } else if (button.hasAttribute("data-remove-binding")) {
            this.removeBinding();
        } else if (button.hasAttribute("data-cancel-binding")) {
            this.dialog.close();
        } else if (button.hasAttribute("data-create-node")) {
            void this.createNode();
        }
    }

    private format(kind: string): void {
        const selection = this.editableSelection();
        if (selection === null || selection.line !== selection.lastLine
            || selection.line.hasAttribute("data-raw-line")) return;
        const {range, line} = selection;
        if (kind === "heading") {
            if (line.dataset.heading !== undefined) {
                delete line.dataset.heading;
                delete line.dataset.prefix;
            } else {
                line.dataset.heading = "2";
                line.dataset.prefix = "## ";
            }
        } else if (!range.collapsed && !range.cloneContents().querySelector("[data-binding]")) {
            const wrapper = document.createElement(kind === "bold" ? "strong" : "em");
            wrapper.dataset.marker = kind === "bold" ? "**" : "*";
            wrapper.append(range.extractContents());
            range.insertNode(wrapper);
            this.placeCaret(wrapper, true);
        }
        this.sync();
    }

    private openBinder(chip: HTMLButtonElement | null): void {
        this.chosenChip = chip;
        this.fields.element("[data-binding-error]").textContent = "";
        this.fields.element("[data-node-result]").replaceChildren();
        const label = this.fields.input("[data-label]");
        const target = this.fields.select("[data-target]");
        const kind = this.fields.select("[data-kind]");
        const year = this.fields.input("[data-year]");
        const binding = chip?.dataset.binding ? bindingAt(chip.dataset.binding, 0, this.vocabulary) : null;
        const selection = this.editableSelection();
        label.value = chip?.textContent ?? selection?.range.toString().trim() ?? "";
        target.value = "";
        year.value = "";
        kind.value = binding?.kind === "relationship" ? "relationship" : "mention";
        if (binding?.kind === "relationship") {
            const attributes = Object.fromEntries(binding.payload.split(",").map(part => part.trim().split(/:\s*/, 2)));
            this.fields.select("[data-predicate]").value = attributes.type ?? "";
            this.fields.select("[data-subject]").value = attributes.subject ?? "";
            target.value = attributes.object ?? "";
            year.value = (attributes.object ?? "").replace(/^year-/, "");
        } else if (binding !== null) {
            target.value = binding.payload;
        }
        this.fields.button("[data-remove-binding]").hidden = chip === null;
        this.updatePicker();
        this.dialog.showModal();
        label.focus();
    }

    private updatePicker(): void {
        const relationship = this.fields.select("[data-kind]").value === "relationship";
        const isYear = relationship && ["issued_year", "title_page_year"].includes(this.fields.select("[data-predicate]").value);
        this.fields.element("[data-relationship]").hidden = !relationship;
        this.fields.element("[data-target-year]").hidden = !isYear;
        this.fields.element("[data-target-node]").hidden = isYear;
        this.fields.element("[data-create-panel]").hidden = isYear;
    }

    private insertBinding(): void {
        const target = this.fields.select("[data-target]");
        const option = target.selectedOptions[0];
        const relationship = this.fields.select("[data-kind]").value === "relationship";
        const predicate = this.fields.select("[data-predicate]").value;
        const subject = this.fields.select("[data-subject]").value;
        const isYear = relationship && ["issued_year", "title_page_year"].includes(predicate);
        const year = this.fields.input("[data-year]").value.trim();
        const label = this.fields.input("[data-label]").value.trim() || (isYear ? year : option?.dataset.title ?? "");
        const error = this.fields.element("[data-binding-error]");
        if (label === "" || /[()\r\n]/.test(label)) {
            error.textContent = "Enter a single-line label without parentheses.";
            return;
        }
        if ((!isYear && !target.value) || (relationship && (!subject || !predicate)) || (isYear && !/^\d{4}$/.test(year))) {
            error.textContent = "Choose the node or complete the relationship fields.";
            return;
        }
        const type = relationship ? "relationship" : option?.dataset.nodeType ?? "";
        const payload = relationship
            ? `type: ${predicate}, subject: ${subject}, object: ${isYear ? "year-" + year : target.value}`
            : target.value;
        const parsed = bindingAt(`@${type}[${payload}](${label})`, 0, this.vocabulary);
        if (parsed === null) {
            error.textContent = "This binding is not allowed by the current article vocabulary.";
            return;
        }
        const chip = bindingChip(parsed);
        if (this.chosenChip !== null) {
            this.chosenChip.replaceWith(chip);
        } else {
            let selection = this.editableSelection();
            if (selection === null) {
                const last = this.surface.lastElementChild;
                if (last instanceof HTMLElement) {
                    const range = document.createRange();
                    range.selectNodeContents(last);
                    range.collapse(false);
                    selection = {range, line: last, lastLine: last};
                }
            }
            if (selection === null || selection.line !== selection.lastLine || selection.line.hasAttribute("data-raw-line")
                || selection.range.cloneContents().querySelector("[data-binding]")) {
                error.textContent = "Select text within one paragraph or heading. Open an existing binding to change it.";
                return;
            }
            selection.range.deleteContents();
            selection.range.insertNode(chip);
        }
        this.dialog.close();
        this.placeCaret(chip, true);
        this.sync();
    }

    private removeBinding(): void {
        if (this.chosenChip === null) return;
        const text = document.createTextNode(this.chosenChip.textContent ?? "");
        this.chosenChip.replaceWith(text);
        this.dialog.close();
        this.placeCaret(text, true);
        this.sync();
    }

    private slugify(value: string): string {
        return value.normalize("NFKD").replace(/\p{M}/gu, "").toLowerCase()
            .replace(/[^a-z0-9]+/g, "-").replace(/^[^a-z]+/, "").slice(0, 64).replace(/-+$/, "");
    }

    private async createNode(): Promise<void> {
        const button = this.fields.button("[data-create-node]");
        const status = this.fields.element("[data-node-result]");
        const location = this.dataset.createUrl;
        if (!location) return;
        button.disabled = true;
        status.textContent = "Creating draft node…";
        try {
            const form = new URLSearchParams({
                _token: this.dataset.createToken ?? "",
                title: this.fields.input("[data-node-title]").value,
                slug: this.fields.input("[data-node-slug]").value,
                type: this.fields.select("[data-node-kind]").value,
            });
            const response = await fetch(location, {method: "POST", body: form, headers: {Accept: "application/json"}});
            if (!response.headers.get("Content-Type")?.includes("application/json")) {
                throw new Error("The editor session may have expired. Save your Markdown and sign in again.");
            }
            const result = await response.json() as NodeOption & {errors?: string[]};
            if (!response.ok) throw new Error(result.errors?.join(" ") || "The node could not be created.");

            const target = this.fields.select("[data-target]");
            const node = new Option(`${result.title} (${result.type}, draft)`, result.slug, false, true);
            node.dataset.nodeType = result.type;
            node.dataset.title = result.title;
            target.add(node);
            this.fields.select("[data-subject]").add(new Option(node.text, result.slug));
            const link = document.createElement("a");
            link.href = result.editUrl;
            link.target = "_blank";
            link.rel = "noopener";
            link.textContent = "Edit draft in a new tab";
            status.replaceChildren("Draft created and selected. ", link);
            this.fields.input("[data-node-title]").value = "";
            const slug = this.fields.input("[data-node-slug]");
            slug.value = "";
            delete slug.dataset.manual;
        } catch (error: unknown) {
            status.textContent = error instanceof Error ? error.message : "The node could not be created.";
        } finally {
            button.disabled = false;
        }
    }
}

customElements.define("wiki-editor", WikiEditor);
