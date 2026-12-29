// Waits until the login is done: opening the next page while it is still running cancels it,
// which ends up on the login page again.
Cypress.Commands.add('login', (email, password, { succeeds = true } = {}) => {
    cy.log('Wait between tests to prevent 429 - Too Many Requests (rate limiting)')
    cy.visit('/login');
    cy.get('[name="email"]').type(email);
    cy.get('[name="password"]').type(password);
    cy.get('button[type="submit"]').click();
    if (succeeds) cy.location('pathname').should('eq', '/notes');
});

Cypress.Commands.add('selectFirstSelectableEmoji', () => {
    // The grid hides picked and suggested emojis client side. Suggestions change once the
    // suggestion data has loaded and 250ms after typing a title, which can hide the emoji
    // about to be clicked, so wait for every picker on the page to settle before picking
    // one. window.emojiSuggestionData says nothing here: the note list fills it for its
    // own filter before a note picker has asked for anything.
    cy.get('[data-cy="emoji-filter-emoji-selector"]').should(($grids) => {
        const { Alpine } = $grids[0].ownerDocument.defaultView;
        expect(Alpine, 'Alpine').to.exist;
        $grids.each((index, grid) => {
            const picker = Alpine.$data(grid);
            expect(!picker.dataUrl || picker.dataLoaded, 'suggestion data loaded').to.be.true;
        });
    });
    cy.wait(300);
    return cy.get('[data-cy="emoji-filter-emoji-selector"] span:visible')
        .first()
        .should('be.visible')
        .then(($emoji) => {
            const emojiText = $emoji.text().trim();
            cy.wrap($emoji).click();
            cy.wait(500);
            return cy.wrap(emojiText);
        });
});
