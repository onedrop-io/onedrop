import type { MermaidPluginOptions } from '@streamdown/mermaid';
import type { DiagramPlugin } from 'streamdown';

type MermaidConfig = Parameters<DiagramPlugin['getMermaid']>[0];

/**
 * Draws ```mermaid blocks in the agent's replies (AGT-005). Mermaid is large, so it loads the first time a reply
 * has a diagram, not with the page. Each diagram is drawn in the theme showing when it's drawn.
 */
export const mermaidDiagrams: DiagramPlugin = {
    name: 'mermaid',
    type: 'diagram',
    language: 'mermaid',
    getMermaid(config?: MermaidConfig) {
        let extra = config;

        return {
            initialize(next: MermaidConfig) {
                extra = next;
            },
            async render(id: string, source: string) {
                const { createMermaidPlugin } =
                    await import('@streamdown/mermaid');
                const dark =
                    document.documentElement.classList.contains('dark');

                return createMermaidPlugin({
                    config: {
                        theme: dark ? 'dark' : 'default',
                        ...extra,
                    } as MermaidPluginOptions['config'],
                })
                    .getMermaid()
                    .render(id, source);
            },
        };
    },
};
