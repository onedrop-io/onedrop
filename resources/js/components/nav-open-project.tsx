import { Link } from '@inertiajs/react';
import {
    ArrowLeft,
    CircleDot,
    GitPullRequest,
    Kanban,
    Laptop,
    ListTodo,
    Plus,
} from 'lucide-react';
import {
    CollapsedTasksMenu,
    UnreadDot,
    WaitingLabel,
} from '@/components/nav-projects';
import { TaskStatusIcon } from '@/components/task-status-icon';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { closeProject } from '@/lib/open-project';
import { useWorkspaceLinks } from '@/lib/workspace-view';
import { board, pullRequests, show } from '@/routes/projects';
import {
    create as createTask,
    show as showTask,
} from '@/routes/projects/tasks';
import type { OpenProject, SidebarTask, TaskStage } from '@/types';

/** The order the sidebar lists an opened project's tasks in. */
const GROUPS: { stage: TaskStage; label: string }[] = [
    { stage: 'in_progress', label: 'In progress' },
    { stage: 'review', label: 'Review' },
    { stage: 'todo', label: 'To do' },
    { stage: 'done', label: 'Done' },
];

/**
 * The sidebar for an opened project (TASK-001): back to everything, its main chat, its board, its pull requests
 * (GIT-022, with a GitHub repository), a new task, and its tasks by column.
 */
export function NavOpenProject({ project }: { project: OpenProject }) {
    const { isCurrentUrl } = useCurrentUrl();
    // Switching between Main and tasks keeps the workspace on the same tab and tool (TASK-004).
    const link = useWorkspaceLinks();
    const { state, isMobile } = useSidebar();
    const iconOnly = state === 'collapsed' && !isMobile;

    return (
        <>
            <SidebarGroup className="px-2 py-0">
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            onClick={closeProject}
                            tooltip={{ children: 'Back to all projects' }}
                            data-test="open-project-back"
                        >
                            <ArrowLeft />
                            <span>Back</span>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            asChild
                            isActive={isCurrentUrl(show(project.id))}
                            tooltip={{ children: `${project.name}: main chat` }}
                        >
                            <Link
                                href={link(project.id, show(project.id).url)}
                                data-test="open-project-main"
                            >
                                {project.working ? (
                                    <TaskStatusIcon
                                        stage="in_progress"
                                        working
                                    />
                                ) : (
                                    <CircleDot />
                                )}
                                <span
                                    className={`truncate ${project.unread ? 'font-semibold' : ''}`}
                                >
                                    Main
                                </span>
                                {!project.working &&
                                    project.main_waiting_for && (
                                        <WaitingLabel
                                            waitingFor={
                                                project.main_waiting_for
                                            }
                                        />
                                    )}
                                {project.unread && (
                                    <UnreadDot data-test="open-project-main-unread" />
                                )}
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            asChild
                            isActive={isCurrentUrl(board(project.id))}
                            tooltip={{ children: 'Board' }}
                        >
                            <Link
                                href={board(project.id)}
                                prefetch
                                data-test="open-project-board"
                            >
                                <Kanban />
                                <span>Board</span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                    {project.pull_requests && (
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                asChild
                                isActive={isCurrentUrl(
                                    pullRequests(project.id),
                                )}
                                tooltip={{ children: 'Pull requests' }}
                            >
                                <Link
                                    href={pullRequests(project.id)}
                                    data-test="open-project-pull-requests"
                                >
                                    <GitPullRequest />
                                    <span>Pull requests</span>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    )}
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            asChild
                            isActive={isCurrentUrl(createTask(project.id))}
                            tooltip={{ children: 'New task' }}
                            className="border border-sidebar-border"
                        >
                            <Link
                                href={link(
                                    project.id,
                                    createTask(project.id).url,
                                )}
                                data-test="open-project-new-task"
                            >
                                <Plus />
                                <span>New task</span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                    {iconOnly &&
                        project.tasks.length > 0 && (
                            // Collapsed to icons, the task list below is hidden: its tasks open in a menu (TASK-001).
                            <SidebarMenuItem>
                                <CollapsedTasksMenu
                                    projectId={project.id}
                                    label={`Tasks in ${project.name}`}
                                    tooltip="Tasks"
                                    tasks={project.tasks}
                                >
                                    <SidebarMenuButton
                                        aria-label="Tasks"
                                        className="relative"
                                        data-test="open-project-tasks-menu"
                                    >
                                        {project.tasks.some(
                                            (task) => task.working,
                                        ) ? (
                                            <TaskStatusIcon
                                                stage="in_progress"
                                                working
                                            />
                                        ) : (
                                            <ListTodo />
                                        )}
                                        {project.tasks.some(
                                            (task) => task.unread,
                                        ) && (
                                            <span
                                                className="absolute top-1 right-1 size-2 rounded-full bg-sky-500"
                                                aria-label="Unread"
                                                data-test="open-project-tasks-unread"
                                            />
                                        )}
                                    </SidebarMenuButton>
                                </CollapsedTasksMenu>
                            </SidebarMenuItem>
                        )}
                </SidebarMenu>
            </SidebarGroup>

            {GROUPS.map(({ stage, label }) => (
                <TaskGroup
                    key={stage}
                    label={label}
                    projectId={project.id}
                    tasks={project.tasks.filter((task) => task.stage === stage)}
                />
            ))}
        </>
    );
}

function TaskGroup({
    label,
    projectId,
    tasks,
}: {
    label: string;
    projectId: number;
    tasks: SidebarTask[];
}) {
    const { isCurrentUrl } = useCurrentUrl();
    const link = useWorkspaceLinks();

    if (tasks.length === 0) {
        return null;
    }

    return (
        <SidebarGroup
            className="px-2 py-0 group-data-[collapsible=icon]:hidden"
            data-test="open-project-group"
        >
            <SidebarGroupLabel>{label}</SidebarGroupLabel>
            <SidebarMenu>
                {tasks.map((task) => {
                    const href = showTask({
                        project: projectId,
                        task: task.id,
                    });

                    return (
                        <SidebarMenuItem key={task.id}>
                            <SidebarMenuButton
                                asChild
                                isActive={isCurrentUrl(href)}
                                className={
                                    task.activity || task.waiting_for
                                        ? 'h-auto min-h-8 py-1.5'
                                        : ''
                                }
                            >
                                <Link
                                    href={link(projectId, href.url)}
                                    data-test="open-project-task"
                                >
                                    <TaskStatusIcon
                                        stage={task.stage}
                                        working={task.working}
                                    />
                                    <span className="flex min-w-0 flex-1 flex-col">
                                        <span
                                            className={`truncate ${task.unread ? 'font-semibold' : ''}`}
                                        >
                                            {task.title}
                                        </span>
                                        {task.activity ? (
                                            <span className="truncate text-xs text-muted-foreground">
                                                {task.activity}
                                            </span>
                                        ) : (
                                            task.waiting_for && (
                                                <WaitingLabel
                                                    waitingFor={
                                                        task.waiting_for
                                                    }
                                                />
                                            )
                                        )}
                                    </span>
                                    {task.worktree && (
                                        <Laptop
                                            className="size-3 shrink-0 text-muted-foreground"
                                            aria-label={`Follows ${task.worktree} on a computer`}
                                            data-test="sidebar-task-worktree"
                                        />
                                    )}
                                    {task.unread && <UnreadDot />}
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    );
                })}
            </SidebarMenu>
        </SidebarGroup>
    );
}
