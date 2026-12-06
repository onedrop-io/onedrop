import { Wrench } from 'lucide-react';
import { cloneElement, isValidElement, useState } from 'react';
import type {
    AnchorHTMLAttributes,
    ComponentProps,
    ElementType,
    HTMLAttributes,
    ReactNode,
} from 'react';
import ReactMarkdown from 'react-markdown';
import type { Components, ExtraProps } from 'react-markdown';
import remarkGfm from 'remark-gfm';
import {
    defaultComponents,
    defaultRehypePlugins,
    defaultUrlTransform,
    Streamdown,
} from 'streamdown';
import CodeHighlight from '@/components/code-highlight';
import PanZoom from '@/components/pan-zoom';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { mermaidDiagrams } from '@/lib/mermaid-diagrams';
import { toolSection } from '@/lib/tool-sections';
import { cn } from '@/lib/utils';
import { openWorkspaceTool, toolFromLink } from '@/lib/workspace-view';

/**
 * A markdown element with our classes, minus react-markdown's `node` prop (not a DOM attribute).
 */
function styled(Tag: ElementType, base: string, extra: object = {}) {
    return function Styled({
        node, // eslint-disable-line no-unused-vars
        className,
        ...props
    }: HTMLAttributes<HTMLElement> & ExtraProps) {
        return <Tag className={cn(base, className)} {...extra} {...props} />;
    };
}

/**
 * Inline code, or a fenced block's code; blocks tagged with a language (```php) get highlighted.
 */
function Code({
    node, // eslint-disable-line no-unused-vars
    className,
    children,
    ...props
}: HTMLAttributes<HTMLElement> & ExtraProps) {
    const language = /language-([\w+#.-]+)/.exec(className ?? '')?.[1];

    return (
        <code
            className={cn(
                'rounded bg-muted px-1 py-0.5 font-mono text-[0.85em]',
                className,
            )}
            {...props}
        >
            {language && typeof children === 'string' ? (
                <CodeHighlight
                    code={children.replace(/\n$/, '')}
                    language={language}
                />
            ) : (
                children
            )}
        </code>
    );
}

const linkClass =
    'font-medium underline underline-offset-2 hover:text-foreground/80';

const components: Components = {
    h1: styled('h1', 'mt-4 mb-2 text-lg font-semibold first:mt-0'),
    h2: styled('h2', 'mt-4 mb-2 text-base font-semibold first:mt-0'),
    h3: styled('h3', 'mt-3 mb-1 font-semibold first:mt-0'),
    h4: styled('h4', 'mt-3 mb-1 font-semibold first:mt-0'),
    p: styled('p', 'my-2 first:mt-0 last:mb-0'),
    a: styled('a', linkClass, { target: '_blank', rel: 'noreferrer' }),
    ul: styled('ul', 'my-2 list-disc space-y-1 pl-5'),
    ol: styled('ol', 'my-2 list-decimal space-y-1 pl-5'),
    blockquote: styled(
        'blockquote',
        'my-2 border-l-2 pl-3 text-muted-foreground',
    ),
    hr: styled('hr', 'my-4 border-border'),
    strong: styled('strong', 'font-semibold'),
    em: styled('em', 'italic'),
    pre: styled(
        'pre',
        'my-2 overflow-x-auto rounded-lg bg-muted p-3 text-xs leading-normal [&>code]:bg-transparent [&>code]:p-0',
    ),
    code: Code,
    table: styled('table', 'my-2 block w-full overflow-x-auto text-left'),
    th: styled('th', 'border-b px-2 py-1 font-semibold'),
    td: styled('td', 'border-b px-2 py-1'),
};

/**
 * A link in the agent's reply. One to a Tools section (`#tool=database`, AGT-022) is a button, with the section's
 * icon, that opens it in the workspace; any other opens in a new tab.
 */
function ChatLink({
    node, // eslint-disable-line no-unused-vars
    className,
    href,
    ...props
}: AnchorHTMLAttributes<HTMLAnchorElement> & ExtraProps) {
    const tool = toolFromLink(href);

    if (tool) {
        const Icon = toolSection(tool)?.icon ?? Wrench;

        return (
            <button
                type="button"
                data-tool={tool}
                className="mx-0.5 inline-flex items-center gap-1.5 rounded-md border bg-background px-2 py-0.5 align-middle text-xs font-medium text-foreground shadow-xs transition-colors hover:bg-accent hover:text-accent-foreground"
                onClick={() => openWorkspaceTool(tool)}
            >
                <Icon className="size-3.5 text-muted-foreground" />
                {props.children}
            </button>
        );
    }

    return (
        <a
            href={href}
            className={cn(linkClass, className)}
            target="_blank"
            rel="noreferrer"
            {...props}
        />
    );
}

const isMermaid = (className: unknown) =>
    typeof className === 'string' && className.includes('language-mermaid');

/**
 * Code in the agent's reply; a ```mermaid block is drawn as a diagram by Streamdown's own code block (AGT-005).
 */
function ChatCode(props: HTMLAttributes<HTMLElement> & ExtraProps) {
    const StreamdownCode = defaultComponents.code as ElementType;

    return isMermaid(props.className) ? (
        <ChatDiagram>
            <StreamdownCode {...props} />
        </ChatDiagram>
    ) : (
        <Code {...props} />
    );
}

const Pre = components.pre as ElementType;

/**
 * A diagram in the agent's reply. A click or tap shows it full screen (AGT-005): drawn to fit a chat bubble, a
 * large one is too small to read, on a phone most of all. The full-screen copy is the diagram already drawn, and it
 * pinches, scrolls and drags to zoom and move around (`PanZoom`).
 * Streamdown's dragging to pan is off in the chat: it caught the tap, and a finger on a diagram couldn't scroll.
 */
function ChatDiagram({ children }: { children: ReactNode }) {
    const [svg, setSvg] = useState<string | null>(null);
    const open = (block: HTMLElement) => {
        const drawn = block.querySelector('[data-streamdown="mermaid"] svg');

        if (drawn) {
            setSvg(drawn.outerHTML);
        }
    };

    return (
        <>
            <div
                role="button"
                tabIndex={0}
                aria-label="Show the diagram full screen"
                title="Show full screen"
                data-test="chat-diagram"
                className="cursor-zoom-in [&_[role=application]]:[touch-action:auto]! [&_[style*=grab]]:cursor-zoom-in!"
                onPointerDownCapture={(event) => event.stopPropagation()}
                onClick={(event) => open(event.currentTarget)}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        open(event.currentTarget);
                    }
                }}
            >
                {children}
            </div>
            <Dialog
                open={svg !== null}
                onOpenChange={(isOpen) => !isOpen && setSvg(null)}
            >
                <DialogContent
                    data-test="chat-diagram-full-screen"
                    className="flex h-dvh w-screen max-w-none flex-col rounded-none border-0 p-4 pt-12 sm:max-w-none"
                >
                    <DialogTitle className="sr-only">Diagram</DialogTitle>
                    <PanZoom className="min-h-0 flex-1">
                        <div
                            className="flex size-full items-center justify-center [&_svg]:h-full [&_svg]:max-h-full [&_svg]:w-full [&_svg]:!max-w-full"
                            dangerouslySetInnerHTML={{ __html: svg ?? '' }}
                        />
                    </PanZoom>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** A code block's frame; a diagram gets none, as Streamdown draws its own. */
function ChatPre(props: HTMLAttributes<HTMLElement> & ExtraProps) {
    const child = props.children;

    if (
        isValidElement<{ className?: string }>(child) &&
        isMermaid(child.props.className)
    ) {
        return cloneElement(child, { 'data-block': 'true' } as object);
    }

    return <Pre {...props} />;
}

const chatComponents: Components = {
    ...components,
    a: ChatLink,
    code: ChatCode,
    pre: ChatPre,
};

/**
 * Renders agent-written markdown (GitHub flavored). Raw HTML is shown as text, never rendered.
 * `components` replaces how some elements render (e.g. the Requirements tab's headings with test results).
 */
export default function Markdown({
    content,
    className,
    components: overrides,
    ...props
}: { content: string; components?: Components } & ComponentProps<'div'>) {
    return (
        <div className={cn('min-w-0 break-words', className)} {...props}>
            <ReactMarkdown
                remarkPlugins={[remarkGfm]}
                components={
                    overrides ? { ...components, ...overrides } : components
                }
            >
                {content}
            </ReactMarkdown>
        </div>
    );
}

/**
 * The agent's replies in the chat (AGT-005), with the same look. Built on Streamdown, so a reply still being written
 * (AGT-017) renders cleanly: half-written bold, a link or a code block isn't shown as raw markdown, and new words
 * fade in. Raw HTML is shown as text, never rendered (no `raw` plugin; the URL transform turns HTML into text).
 */
export function ChatMarkdown({
    content,
    streaming = false,
    className,
    ...props
}: {
    content: string;
    /** Still being written. */
    streaming?: boolean;
} & ComponentProps<'div'>) {
    return (
        <div className={cn('min-w-0 break-words', className)} {...props}>
            <Streamdown
                mode={streaming ? 'streaming' : 'static'}
                parseIncompleteMarkdown={streaming}
                isAnimating={streaming}
                animated={{ animation: 'fadeIn', sep: 'word' }}
                rehypePlugins={[defaultRehypePlugins.harden]}
                urlTransform={defaultUrlTransform}
                controls={false}
                linkSafety={{ enabled: false }}
                components={chatComponents}
                plugins={{ mermaid: mermaidDiagrams }}
            >
                {content}
            </Streamdown>
        </div>
    );
}
