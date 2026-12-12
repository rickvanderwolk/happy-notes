describe('Saving a note body', () => {
    const openFirstNote = () => {
        cy.get('[data-cy="note-list"] [data-cy="note-list-item"]').first().click();
        cy.get('[data-cy="note-body"] [contenteditable="true"]').first().as('body');
        cy.clock(Date.now(), ['setTimeout', 'clearTimeout']);
    };

    const typeAndSave = (text) => {
        cy.get('@body').click().type(text);
        cy.tick(1000);
        cy.wait('@save');
    };

    beforeEach(() => {
        cy.request('POST', `${Cypress.config('baseUrl')}/api/test/reset-filters`);
        const user = Cypress.expose('users').user1;
        cy.login(user.email, user.password);
    });

    it('Retries a failed save and shows a dialog once it keeps failing', () => {
        let attempts = 0;
        cy.intercept('POST', '**/body', (req) => {
            attempts++;
            req.reply({ statusCode: 500 });
        }).as('save');
        openFirstNote();

        typeAndSave('x');
        [2000, 5000].forEach((ms) => {
            cy.get('[data-cy="dialog-ok"]').should('not.exist');
            cy.tick(ms);
            cy.wait('@save');
        });
        cy.get('[data-cy="dialog-ok"]').should('not.exist');
        cy.tick(15000);
        cy.wait('@save');

        cy.get('.app-dialog').should('contain.text', 'could not be saved');
        cy.then(() => expect(attempts).to.eq(4));
        cy.get('[data-cy="dialog-ok"]').click();

        cy.get('@body').type('y');
        cy.tick(1000);
        cy.wait('@save');
        cy.tick(22000);
        cy.get('[data-cy="dialog-ok"]').should('not.exist');
    });

    it('Saves on the retry when the first attempt fails', () => {
        const text = `Saved on retry ${Date.now()}`;
        let attempts = 0;
        cy.intercept('POST', '**/body', (req) => {
            attempts++;
            if (attempts === 1) {
                req.reply({ statusCode: 500 });
            }
        }).as('save');
        openFirstNote();

        typeAndSave(text);
        cy.tick(2000);
        cy.wait('@save').its('response.statusCode').should('eq', 200);
        cy.get('[data-cy="dialog-ok"]').should('not.exist');

        cy.clock().invoke('restore');
        cy.reload();
        cy.get('[data-cy="note-body"]').should('contain.text', text);
    });

    it('Says right away when the session has expired', () => {
        let attempts = 0;
        cy.intercept('POST', '**/body', (req) => {
            attempts++;
            req.reply({ statusCode: 419 });
        }).as('save');
        openFirstNote();

        typeAndSave('x');

        cy.get('.app-dialog').should('contain.text', 'logged out');
        cy.tick(22000);
        cy.then(() => expect(attempts).to.eq(1));
    });
});
