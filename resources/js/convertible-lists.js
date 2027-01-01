import EditorChecklist from '@editorjs/checklist'
import EditorList from '@editorjs/list'

/**
 * EditorJS converts a block by passing a single string from one tool to the other, and both
 * list plugins read that string as one item. These versions put a newline between the items,
 * so the receiving list can split them again. A browser shows a newline as a space, so
 * converting to a paragraph or header still gives one line of text.
 */
const splitItems = (content) => {
    // Checklist items are also separated by ". ", which is not part of the item itself
    const items = content.split(/(?:\. )?\n/).map((item) => item.trim()).filter(Boolean)

    return items.length > 0 ? items : ['']
}

const singleLine = (html) => html.replace(/\s*(?:<br\s*\/?>|\n)\s*/gi, ' ').trim()

const flatten = (items) => items.flatMap((item) => [singleLine(item.content), ...flatten(item.items ?? [])])

export class List extends EditorList {
    static get conversionConfig() {
        return {
            export: ({ items }) => flatten(items).filter(Boolean).join('\n'),
            import: (content, config) => ({
                ...super.conversionConfig.import(content, config),
                items: splitItems(content).map((item) => ({ content: item, meta: {}, items: [] })),
            }),
        }
    }
}

export class Checklist extends EditorChecklist {
    static get conversionConfig() {
        return {
            export: ({ items }) => items.map(({ text }) => singleLine(text)).join('. \n'),
            import: (content) => ({
                items: splitItems(content).map((text) => ({ text, checked: false })),
            }),
        }
    }
}
