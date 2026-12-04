import { AbsoluteFill, Img, staticFile } from 'remotion';
import {
    AMBER,
    BODY,
    Backdrop,
    CREAM,
    DISPLAY,
    MUTED,
    Mark,
    ORANGE,
    PEACH,
    useBrandFonts,
} from './brand';
import type { RecipeProps } from './Recipe';

/** A recipe's link preview (RECIPE-001): 1200×630, its title beside a picture from its video. */
export const CARD_WIDTH = 1200;
export const CARD_HEIGHT = 630;

export function Card({
    title,
    audience,
    tagline,
    words,
    picture,
    onPhone = false,
}: RecipeProps & {
    picture: string | null;
    /** The picture is a phone's screen (a video all on a phone), shown in a phone. */
    onPhone?: boolean;
}) {
    useBrandFonts();

    return (
        <AbsoluteFill style={{ fontFamily: BODY, color: CREAM }}>
            <Backdrop frame={0} />
            <div
                style={{ position: 'absolute', left: 64, top: 70, width: 520 }}
            >
                <div
                    style={{
                        display: 'flex',
                        alignItems: 'center',
                        gap: 14,
                        fontSize: 30,
                        fontWeight: 500,
                        letterSpacing: '-0.02em',
                    }}
                >
                    <Mark size={44} />
                    <span style={{ display: 'flex', alignItems: 'baseline' }}>
                        onedrop
                        <span
                            style={{
                                width: 13,
                                height: 4,
                                marginLeft: 3,
                                background: AMBER,
                                display: 'inline-block',
                            }}
                        />
                    </span>
                </div>
                <div
                    style={{
                        marginTop: 64,
                        fontSize: 19,
                        fontWeight: 600,
                        letterSpacing: '0.2em',
                        color: PEACH,
                    }}
                >
                    {`${words?.card ?? 'Recipe'}${audience ? ` · ${audience}` : ''}`.toUpperCase()}
                </div>
                <div
                    style={{
                        marginTop: 16,
                        fontFamily: DISPLAY,
                        fontSize: 76,
                        fontWeight: 800,
                        letterSpacing: '-0.04em',
                        lineHeight: 0.98,
                    }}
                >
                    {title}
                </div>
                <div
                    style={{
                        marginTop: 12,
                        fontFamily: DISPLAY,
                        fontSize: 44,
                        fontWeight: 700,
                        letterSpacing: '-0.03em',
                        lineHeight: 1.08,
                        backgroundImage: `linear-gradient(90deg, ${ORANGE}, ${PEACH})`,
                        WebkitBackgroundClip: 'text',
                        backgroundClip: 'text',
                        color: 'transparent',
                    }}
                >
                    {tagline}
                </div>
                <div style={{ marginTop: 34, fontSize: 24, color: MUTED }}>
                    {words?.watch ?? 'Watch it in a minute. No code.'}
                </div>
            </div>
            {picture && onPhone && (
                <div
                    style={{
                        position: 'absolute',
                        left: 760,
                        top: 64,
                        padding: 10,
                        borderRadius: 46,
                        background: 'linear-gradient(160deg, #2a2522, #0d0b0a)',
                        boxShadow:
                            '0 40px 100px rgba(0,0,0,0.6), 0 0 0 1px rgba(255,255,255,0.1)',
                        transform: 'rotate(4deg)',
                    }}
                >
                    <Img
                        src={staticFile(picture)}
                        style={{
                            width: 300,
                            height: 649,
                            borderRadius: 37,
                            display: 'block',
                        }}
                    />
                </div>
            )}
            {picture && !onPhone && (
                <div
                    style={{
                        position: 'absolute',
                        left: 640,
                        top: 110,
                        width: 720,
                        height: 405,
                        borderRadius: 18,
                        overflow: 'hidden',
                        boxShadow:
                            '0 40px 100px rgba(0,0,0,0.6), 0 0 0 1px rgba(255,255,255,0.1)',
                        transform:
                            'perspective(1400px) rotateY(-14deg) rotateX(4deg)',
                    }}
                >
                    <Img
                        src={staticFile(picture)}
                        style={{
                            width: 720,
                            height: 405,
                            objectFit: 'cover',
                            objectPosition: 'left top',
                        }}
                    />
                </div>
            )}
        </AbsoluteFill>
    );
}
