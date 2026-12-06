import { Composition } from 'remotion';
import { Card, CARD_HEIGHT, CARD_WIDTH } from './Card';
import { FPS, Recipe, totalFrames } from './Recipe';
import { POSTER_HEIGHT, POSTER_WIDTH, Thumbnail } from './Thumbnail';
import type { RecipeProps } from './Recipe';
import {
    Worktrees,
    WORKTREES_ENGLISH,
    WORKTREES_FPS,
    WORKTREES_FRAMES,
} from './Worktrees';

const placeholder: RecipeProps = {
    title: 'Your first app',
    tagline: 'on the AI you already pay for',
    scenes: [],
};

export function Root() {
    return (
        <>
            <Composition
                id="Recipe"
                component={Recipe}
                fps={FPS}
                width={1920}
                height={1080}
                durationInFrames={totalFrames(placeholder)}
                defaultProps={placeholder}
                calculateMetadata={({ props }) => ({
                    durationInFrames: totalFrames(props),
                })}
            />
            <Composition
                id="Worktrees"
                component={Worktrees}
                fps={WORKTREES_FPS}
                width={1920}
                height={1080}
                durationInFrames={WORKTREES_FRAMES}
                defaultProps={{
                    casts: {},
                    shots: {},
                    wake: null,
                    repository: '~/code/shop',
                    words: WORKTREES_ENGLISH,
                    music: false,
                }}
            />
            <Composition
                id="Card"
                component={Card}
                fps={FPS}
                width={CARD_WIDTH}
                height={CARD_HEIGHT}
                durationInFrames={1}
                defaultProps={{ ...placeholder, picture: null, onPhone: false }}
            />
            <Composition
                id="Thumbnail"
                component={Thumbnail}
                fps={FPS}
                width={POSTER_WIDTH}
                height={POSTER_HEIGHT}
                durationInFrames={1}
                defaultProps={{
                    name: '',
                    picture: null,
                    from: null,
                    poster: null,
                }}
            />
        </>
    );
}
