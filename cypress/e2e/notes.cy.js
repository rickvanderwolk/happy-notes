describe("Notes Tests", () => {
    beforeEach(() => {
        cy.request('POST', `${Cypress.config('baseUrl')}/api/test/reset-filters`);
        const user = Cypress.expose("users").user1;
        cy.login(user.email, user.password);
    });

    it("Create new note", () => {
        const tempId = `${Date.now()}`;
        let selectedEmojis = [];
        cy.get('[data-cy="create-new-note"]').click();
        cy.get('[data-cy="new-note-title"]').type(`My first note - ${tempId}`);
        cy.selectFirstSelectableEmoji().then((emoji) => { selectedEmojis.push(emoji); return cy.selectFirstSelectableEmoji(); }).then((emoji) => { selectedEmojis.push(emoji); });
        cy.get('[data-cy="save-new-note"]').click();
        cy.get('[data-cy="note-list"]').should('be.visible');
        cy.get('[data-cy="note-list"] [data-cy="note-list-item"]').first().should("contain", `My first note - ${tempId}`).as("firstNote");
        cy.get("@firstNote").find('[data-cy="emoji-wrapper"]').should("be.visible");
        selectedEmojis.forEach((emoji) => { cy.get("@firstNote").find('[data-cy="emoji-wrapper"]').should("contain.text", emoji); });
    });

    it("Keeps typing in the title after picking an emoji on a new note", () => {
        cy.get('[data-cy="create-new-note"]').click();
        cy.get('[data-cy="new-note-title"]').type("Buy coffee");
        cy.selectFirstSelectableEmoji();
        cy.focused().should("have.attr", "data-cy", "new-note-title").type(" for friends");
        cy.location("pathname").should("eq", "/notes/new");
        cy.get('[data-cy="new-note-title"]').should("have.value", "Buy coffee for friends");
    });

    it("Edit note title", () => {
        const updatedTitle = `Updated Note - ${Date.now()}`;
        cy.get('[data-cy="note-list"] [data-cy="note-list-item"]').first().as("firstNote");
        cy.get("@firstNote").click();
        cy.get('[data-cy="note-title"]').click();
        cy.get('[data-cy="note-title-editor"]').type(updatedTitle);
        cy.get('[data-cy="save-note"]').click();
        cy.wait(1000);
        cy.get('[data-cy="note-title"]').should("contain.text", updatedTitle);
    });

    it("Edit note emojis", () => {
        let selectedEmojis = [];
        cy.get('[data-cy="note-list"] [data-cy="note-list-item"]').first().as("firstNote");
        cy.get("@firstNote").click();
        cy.get('[data-cy="note-emoji-wrapper"]').as('emojiWrapper');
        cy.get('[data-cy="note-emoji-wrapper"]').click();
        cy.selectFirstSelectableEmoji().then((emoji) => { selectedEmojis.push(emoji); return cy.selectFirstSelectableEmoji(); }).then((emoji) => { selectedEmojis.push(emoji); });
        cy.get('[data-cy="save-note-emojis"]').click();
        cy.wait(1000);
        selectedEmojis.forEach((emoji) => {
            console.log('check emoji: ' + emoji);
            cy.get('[data-cy="note-emoji-wrapper"]').should("contain.text", emoji);
        });
    });

    it("Edit note body", () => {
        const bodyText = `Note body text - ${Date.now()}`;
        cy.get('[data-cy="note-list"] [data-cy="note-list-item"]').first().as("firstNote");
        cy.get("@firstNote").click();
        // Target the contenteditable EditorJS builds, not the wrapper. Cypress retries
        // this until the editor has initialised, instead of racing it.
        cy.get('[data-cy="note-body"] [contenteditable="true"]').first().click().type(bodyText);
        cy.wait(1000);
        cy.reload();
        cy.get('[data-cy="note-body"]').should("contain.text", bodyText);
    });

    it("Loads the editor on a second note without a page reload", () => {
        // Regression: editor.js is an ES module, so the browser evaluates it once. With
        // client side navigation the script tag is re-inserted but not re-run, which left
        // the body empty on every note after the first until a hard refresh.
        cy.get('[data-cy="note-list"] [data-cy="note-list-item"]').eq(0).click();
        cy.get('[data-cy="note-body"] [contenteditable="true"]').should("exist");

        cy.get('[aria-label="Done"]').click();
        cy.get('[data-cy="note-list"]').should("be.visible");

        cy.get('[data-cy="note-list"] [data-cy="note-list-item"]').eq(1).click();
        cy.get('[data-cy="note-body"] [contenteditable="true"]').should("exist");
        cy.get('#editor-placeholder').should("not.exist");
    });

    // The list query selects specific columns, so a note card losing its progress bar is
    // a silent failure mode. The seeder gives a share of the notes a progress value.
    it("Shows progress bars on the note list", () => {
        cy.get('[data-cy="note-list"]').should('be.visible');
        cy.get('[data-cy="note-list"] .note-progress .progress-bar')
            .should('have.length.greaterThan', 0)
            .first()
            .should('have.attr', 'aria-valuenow');
    });

    // Infinite scroll fetches pages of cards separately, so the thing that must hold is
    // that scrolling to the end shows every note exactly once: nothing skipped, nothing
    // duplicated.
    it("Scrolls through every note without skipping or repeating one", () => {
        cy.request({ url: '/api/test/note-count', failOnStatusCode: false }).then((res) => {
            const expected = res.body.count;

            const scrollToEnd = () => {
                cy.scrollTo('bottom');
                cy.get('#loading').then(($el) => {
                    if ($el.text().includes("That's all!")) {
                        return;
                    }
                    cy.wait(300);
                    scrollToEnd();
                });
            };

            cy.get('[data-cy="note-list-item"]').should('have.length', 15);
            scrollToEnd();

            cy.get('[data-cy="note-list-item"]').should('have.length', expected);
            cy.get('[data-cy="note-list-item"]').then(($cards) => {
                const ids = [...$cards].map((c) => c.id);
                expect(new Set(ids).size, 'every rendered note is unique').to.eq(expected);
            });
        });
    });

    it("Nests a list item with two spaces and outdents it with Backspace", () => {
        const title = `List note - ${Date.now()}`;
        cy.get('[data-cy="create-new-note"]').click();
        cy.get('[data-cy="new-note-title"]').type(title);
        cy.selectFirstSelectableEmoji();
        cy.get('[data-cy="save-new-note"]').click();
        cy.contains('[data-cy="note-list-item"]', title).click();

        cy.get('[data-cy="note-body"] [contenteditable="true"]').first().click();
        cy.get('.ce-toolbar__plus').click();
        cy.contains('.ce-popover-item', 'Unordered List').click();
        cy.focused().type('one{enter}  two');

        cy.get('.cdx-list__item-children .cdx-list__item-content').should('have.text', 'two');

        cy.focused().type('{moveToStart}{backspace}');

        cy.get('.cdx-list__item-children').should('not.exist');
        cy.get('.cdx-list > .cdx-list__item').should('have.length', 2).last().should('contain.text', 'two');
    });

    it("Keeps every item when a list is converted to a checklist and back", () => {
        const title = `Convert note - ${Date.now()}`;
        const convertTo = (name) => {
            cy.get('.ce-toolbar__settings-btn').click();
            cy.contains('.ce-popover-item', 'Convert to').click();
            cy.get('.ce-popover--nested').contains('.ce-popover-item', name).click();
        };
        const shouldHaveItems = (selector, expected) => cy.get(selector)
            .should(($items) => expect([...$items].map((item) => item.textContent)).to.deep.eq(expected));

        cy.get('[data-cy="create-new-note"]').click();
        cy.get('[data-cy="new-note-title"]').type(title);
        cy.selectFirstSelectableEmoji();
        cy.get('[data-cy="save-new-note"]').click();
        cy.contains('[data-cy="note-list-item"]', title).click();

        cy.get('[data-cy="note-body"] [contenteditable="true"]').first().click();
        cy.get('.ce-toolbar__plus').click();
        cy.contains('.ce-popover-item', 'Unordered List').click();
        cy.focused().type('one.{enter}two{enter}  nested{enter}four');

        cy.get('.cdx-list__item-content').first().click();
        convertTo('Checklist');
        shouldHaveItems('.cdx-checklist__item-text', ['one.', 'two', 'nested', 'four']);

        cy.get('.cdx-checklist__item-text').first().click();
        convertTo('Ordered List');
        shouldHaveItems('.cdx-list-ordered > .cdx-list__item > .cdx-list__item-content', ['one.', 'two', 'nested', 'four']);

        cy.get('.cdx-list__item-content').first().click();
        convertTo('Text');
        cy.get('.cdx-list').should('not.exist');
        cy.get('.ce-paragraph').first().should(($text) => {
            expect($text[0].innerText).to.eq('one. two nested four');
        });
    });

    it("Copies the whole note or a single block as readable text", () => {
        const title = `Copy note - ${Date.now()}`;
        const copiedText = () => cy.get('@clipboardWrite')
            .then((stub) => stub.lastCall.args[0][0].getType('text/plain'))
            .then((blob) => blob.text());

        cy.get('[data-cy="create-new-note"]').click();
        cy.get('[data-cy="new-note-title"]').type(title);
        cy.selectFirstSelectableEmoji();
        cy.get('[data-cy="save-new-note"]').click();
        cy.contains('[data-cy="note-list-item"]', title).click();

        cy.get('[data-cy="note-body"] [contenteditable="true"]').first().click();
        cy.get('.ce-toolbar__plus').click();
        cy.contains('.ce-popover-item', 'Ordered List').click();
        cy.focused().type('one{enter}two{enter}{enter}');
        // Typing hides the toolbar; clicking the new empty paragraph brings it back
        cy.get('.ce-paragraph').last().click();
        cy.get('.ce-toolbar__plus').click();
        cy.contains('.ce-popover-item', 'Checklist').click();
        cy.focused().type('done{enter}todo');
        cy.get('.cdx-checklist__item-checkbox').first().click();

        cy.window().then((win) => cy.stub(win.navigator.clipboard, 'write').as('clipboardWrite').resolves());

        cy.get('[data-cy="copy-note"]').click();
        copiedText().should('eq', `${title}\n\n1. one\n2. two\n\n- [x] done\n- [ ] todo`);

        cy.get('.cdx-checklist__item-text').last().click();
        cy.get('.ce-toolbar__settings-btn').click();
        cy.contains('.ce-popover-item', 'Copy').click();
        copiedText().should('eq', '- [x] done\n- [ ] todo');
    });

    // Deletes a note it made itself, so the seeded notes other specs rely on stay put
    // whatever order the specs run in.
    it("Delete note", () => {
        const title = `Note to delete - ${Date.now()}`;
        cy.get('[data-cy="create-new-note"]').click();
        cy.get('[data-cy="new-note-title"]').type(title);
        cy.selectFirstSelectableEmoji();
        cy.get('[data-cy="save-new-note"]').click();
        cy.get('[data-cy="note-list"]').should('be.visible');

        cy.contains('[data-cy="note-list-item"]', title).click();
        cy.get('[data-cy="delete-note"]').click();
        cy.get('[data-cy="dialog-confirm"]').click();
        cy.get('[data-cy="note-list"]').should('be.visible');
        cy.contains('[data-cy="note-list-item"]', title).should('not.exist');
    });
});
