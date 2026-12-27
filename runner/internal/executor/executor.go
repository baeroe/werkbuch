// Package executor runs one run of werkbuch on this machine (spec 6.4, 7.8, 8.1): the working folder (worktree of the
// strand), the setup command, the private files (MCP configuration with `werkbuch-run`, system prompt), the CLI in a
// process group of its own, its log in batches (at most about once a second) and the result. From the claim until
// werkbuch took the result, a lease keeps the heartbeat going and stops the run on cancel, time limit (SIGTERM, after the
// grace SIGKILL, descendants outside the group included) or when werkbuch gave the attempt away (409 `run_replaced`,
// 404: the run stops at once and reports nothing, A475). Two runs of one strand never work in its folder at once.
package executor

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"os"
	"os/exec"
	"path"
	"path/filepath"
	"regexp"
	"runtime"
	"slices"
	"sort"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"

	"github.com/baeroe/werkbuch/runner/internal/adapters"
	_ "github.com/baeroe/werkbuch/runner/internal/adapters/claude"
	_ "github.com/baeroe/werkbuch/runner/internal/adapters/codex"
	"github.com/baeroe/werkbuch/runner/internal/client"
	"github.com/baeroe/werkbuch/runner/internal/clis"
	"github.com/baeroe/werkbuch/runner/internal/git"
	"github.com/baeroe/werkbuch/runner/internal/hooks"
	"github.com/baeroe/werkbuch/runner/internal/mcpconfig"
	"github.com/baeroe/werkbuch/runner/internal/procs"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
	"github.com/baeroe/werkbuch/runner/internal/redact"
	"github.com/baeroe/werkbuch/runner/internal/sysexec"
)

// RunTokenEnv carries the run token to Codex, which reads its MCP token from the environment.
const RunTokenEnv = "WERKBUCH_RUN_TOKEN"

// MCPStartTimeout is how long Claude Code waits for a local MCP server to start, in milliseconds (`MCP_TIMEOUT`, by
// default 30 s, measured with 2.1.332): room for the first download of `npx`; the machine may set its own.
const MCPStartTimeout = "60000"

// Drain is how long the runner reads the output of a CLI that ended while a descendant still holds it.
const Drain = 2 * time.Second

// Executor holds what every run needs.
type Executor struct {
	Client *client.Client
	Git    *git.Manager
	// Repos maps a project identifier to a repository for projects werkbuch sends none for (A491).
	Repos  func() map[string]string
	Report func() protocol.Report
	Log    *slog.Logger
	// Werkbuch hears of an MCP server other than werkbuch-run that offered werkbuch's tools (A495).
	Werkbuch func(server string)
	// Procs is the folder of the records of running CLIs ("" keeps none).
	Procs string
	// Grace is the time between SIGTERM and SIGKILL (spec 6.4: 10 s).
	Grace time.Duration
	// Flush is how often the log goes to werkbuch (spec 6.4: at most about once a second).
	Flush time.Duration
	// Heartbeat is the interval of heartbeats until werkbuch names one.
	Heartbeat time.Duration
	// Retry is how long the runner tries to deliver a result: as long as werkbuch may be down for an update (WEBU-97).
	Retry time.Duration
	// LookPath finds the binary of a CLI (tests point it at a fake).
	LookPath func(string) (string, error)
	// OS is the system the runner runs on (runtime.GOOS unless a test says otherwise).
	OS string
	// RenewBefore is how long before its expiry the git token of a run is renewed (WEBU-31: 10 min).
	RenewBefore time.Duration
	// RenewRetry is the first pause after a failed renewal (5 s, doubling up to a minute).
	RenewRetry time.Duration

	once    sync.Once
	pulse   atomic.Int64
	slotsMu sync.Mutex
	slots   map[string]*slot // working folder name → its turn (one run at a time), gone when nobody waits
}

type slot struct {
	turn  chan struct{}
	users int
}

// SetHeartbeat changes the interval of heartbeats (werkbuch names it in every answer).
func (x *Executor) SetHeartbeat(d time.Duration) { x.pulse.Store(int64(d)) }

func (x *Executor) heartbeat() time.Duration {
	if d := time.Duration(x.pulse.Load()); d > 0 {
		return d
	}
	return x.Heartbeat
}

func (x *Executor) defaults() { x.once.Do(x.setDefaults) }

func (x *Executor) setDefaults() {
	if x.Grace == 0 {
		x.Grace = 10 * time.Second
	}
	if x.Flush == 0 {
		x.Flush = time.Second
	}
	if x.Heartbeat == 0 {
		x.Heartbeat = 15 * time.Second
	}
	if x.Retry == 0 {
		x.Retry = 15 * time.Minute
	}
	if x.RenewBefore == 0 {
		x.RenewBefore = 10 * time.Minute
	}
	if x.RenewRetry == 0 {
		x.RenewRetry = 5 * time.Second
	}
	if x.LookPath == nil {
		x.LookPath = exec.LookPath
	}
	if x.OS == "" {
		x.OS = runtime.GOOS
	}
	if x.Log == nil {
		x.Log = slog.New(redact.Handler{Next: slog.NewTextHandler(io.Discard, nil)})
	}
	if x.Report == nil {
		x.Report = func() protocol.Report { return protocol.Report{} }
	}
}

// stop reasons besides the statuses canceled and timed_out
const (
	replaced = "replaced"
	shutdown = "shutdown"
)

// Run executes the run until it ends and reports its result; it returns the status werkbuch heard ("" when none).
func (x *Executor) Run(ctx context.Context, e *Execution) string {
	x.defaults()
	run := e.Run
	log := x.Log.With("run", run.ID, "attempt", run.Attempt, "type", run.Type)
	redact.Hold(run.Werkbuch.Token)
	defer redact.Release(run.Werkbuch.Token)
	if run.Git != nil {
		redact.Hold(run.Git.Token)
		defer redact.Release(run.Git.Token)
	}
	for _, secret := range run.Secrets() {
		redact.Hold(secret)
		defer redact.Release(secret)
	}

	tok := &gitToken{}
	defer tok.release()

	l := newLease(ctx, x, e, log)
	sender := newSender(x, e, l)
	result, reason := x.execute(l, e, sender, tok, log)
	sender.close()

	status := ""
	switch reason {
	case replaced, shutdown:
	case protocol.Canceled, protocol.TimedOut:
		result = stoppedResult(reason, run, result)
		fallthrough
	default:
		result.Attempt = run.Attempt
		// before every try: the comments the session took (a failed confirmation would become a correction) and the log
		before := func() bool { l.confirm(ctx); return sender.flush() }
		if x.deliver(ctx, run.ID, result, before, log) {
			status = result.Status
		}
	}
	l.stop()
	log.Info("run ended", "status", result.Status, "reason", reason, "reported", status != "")
	e.finish(firstNonEmpty(status, reason, result.Status))
	return status
}

func stoppedResult(reason string, run protocol.Run, from protocol.Result) protocol.Result {
	msg := "canceled"
	if reason == protocol.TimedOut {
		msg = fmt.Sprintf("time limit of %d minutes", run.TimeoutMinutes)
	}
	return protocol.Result{Status: reason, Error: &msg, SessionID: from.SessionID, Usage: from.Usage}
}

func firstNonEmpty(v ...string) string {
	for _, s := range v {
		if s != "" {
			return s
		}
	}
	return ""
}

func failed(msg string) protocol.Result {
	msg = adapters.Cut(redact.String(msg), protocol.ErrorMax)
	return protocol.Result{Status: protocol.Failed, Error: &msg}
}

// repo is the repository of a run: the one of werkbuch's `git`, else (only then, A491) a local one of `config.yaml`.
func (x *Executor) repo(run protocol.Run) string {
	if run.Git != nil && run.Git.RepoURL != "" {
		return run.Git.RepoURL
	}
	if x.Repos != nil {
		return x.Repos()[run.Project.Identifier]
	}
	return ""
}

// spec says where a run works: the strand's worktree (its name or ID), else a folder of the run; a round of the
// manager works in the checkouts (one round at a time).
func (x *Executor) spec(run protocol.Run) git.Spec {
	if run.Type == protocol.Manage {
		return git.Spec{Name: git.Checkouts}
	}
	spec := git.Spec{Repo: x.repo(run), Name: "run-" + run.ID}
	// the teardown is written to the meta of a worktree at every run and read when it goes: a light run in a strand's
	// worktree must keep it; only the throwaway folder of a light run (no setup ran there) has none
	if run.TeardownCommand != nil && !(run.Light && spec.Name == "run-"+run.ID) {
		spec.Teardown = *run.TeardownCommand
	}
	if run.HeadSHA != nil {
		spec.Head = *run.HeadSHA
	}
	if run.BaseBranch != nil {
		spec.Base = *run.BaseBranch
	}
	if run.Thread != nil && run.Type != protocol.Review {
		spec.Name = run.Thread.ID
		if run.TeardownCommand != nil {
			spec.Teardown = *run.TeardownCommand
		}
		if run.Thread.Worktree != nil && *run.Thread.Worktree != "" {
			spec.Name = *run.Thread.Worktree
		}
		if run.Thread.BaseBranch != nil {
			spec.Base = *run.Thread.BaseBranch
		}
		spec.Branch = "agent/" + run.Thread.ID
		if run.Thread.Branch != nil && *run.Thread.Branch != "" {
			spec.Branch = *run.Thread.Branch
		}
	}
	return spec
}

// slot takes the working folder of a run for it alone; a second run of the strand waits (its heartbeat goes on). The
// wait counts against its time limit: werkbuch hands out at most one run per strand anyway, so this only guards (A497).
func (x *Executor) slot(ctx context.Context, name string) (func(), error) {
	x.slotsMu.Lock()
	if x.slots == nil {
		x.slots = map[string]*slot{}
	}
	sl := x.slots[name]
	if sl == nil {
		sl = &slot{turn: make(chan struct{}, 1)}
		x.slots[name] = sl
	}
	sl.users++
	x.slotsMu.Unlock()
	leave := func() {
		x.slotsMu.Lock()
		if sl.users--; sl.users == 0 {
			delete(x.slots, name)
		}
		x.slotsMu.Unlock()
	}
	select {
	case sl.turn <- struct{}{}:
		return func() { <-sl.turn; leave() }, nil
	case <-ctx.Done():
		leave()
		return nil, ctx.Err()
	}
}

// TrySlot takes the working folder of a run without waiting (the sweep, A497): false while a run has it or waits for it.
func (x *Executor) TrySlot(name string) (func(), bool) {
	x.slotsMu.Lock()
	defer x.slotsMu.Unlock()
	if x.slots == nil {
		x.slots = map[string]*slot{}
	}
	if sl := x.slots[name]; sl != nil {
		return nil, false
	}
	sl := &slot{turn: make(chan struct{}, 1), users: 1}
	sl.turn <- struct{}{}
	x.slots[name] = sl
	return func() {
		<-sl.turn
		x.slotsMu.Lock()
		if sl.users--; sl.users == 0 {
			delete(x.slots, name)
		}
		x.slotsMu.Unlock()
	}, true
}

// slotCount is the number of working folders with a run or a waiting one (tests).
func (x *Executor) slotCount() int {
	x.slotsMu.Lock()
	defer x.slotsMu.Unlock()
	return len(x.slots)
}

// StopTimeout is how long the stop command of a project may take before the result of the run goes on.
const StopTimeout = 3 * time.Minute

// GroupGrace is how long what a CLI left running in its group gets after the CLI ended by itself.
const GroupGrace = 2 * time.Second

// Teardown runs the teardown command of a folder before it goes (also for the sweep of the daemon).
func (x *Executor) Teardown(ctx context.Context, dir, command string) {
	if _, err := hooks.Run(ctx, dir, command, nil); err != nil {
		x.Log.Warn("teardown failed", "dir", dir, "err", err)
	}
}

// execute runs the CLI; the reason is why the run stopped before the CLI ended by itself ("" when it did: a decision
// of the lease after that changes nothing).
func (x *Executor) execute(l *lease, e *Execution, s *sender, tok *gitToken, log *slog.Logger) (protocol.Result, string) {
	run := e.Run
	ctx := l.ctx
	adapter := adapters.For(run.CLI)
	if adapter == nil {
		return failed("the runner does not know the CLI " + run.CLI), ""
	}
	binary, err := x.LookPath(run.CLI)
	if err != nil {
		return failed(run.CLI + " is not installed on the runner"), ""
	}
	if run.Type == protocol.Manage {
		// a round whose shell would run without the sandbox it was seen holding in does not start (WEBU-281)
		out, _ := sysexec.Run(ctx, binary, "--version")
		if problem := adapters.RoundProblem(run.CLI, clis.Version(string(out)), x.OS); problem != "" {
			return failed("no round of the manager on this runner: " + problem), ""
		}
	}

	spec := x.spec(run)
	name, err := git.Name(spec.Name)
	if err != nil {
		return failed(err.Error()), ""
	}
	release, err := x.slot(ctx, name)
	if err != nil {
		return protocol.Result{}, l.reason()
	}
	defer release()

	// the token of git lives in a private folder of its own from the clone on (not in the one a light run may read, A531)
	if run.Git != nil && run.Git.RepoURL != "" && run.Git.Token != "" {
		secret, err := mcpconfig.Folder()
		if err != nil {
			return failed("git token: " + err.Error()), ""
		}
		defer secret.Remove()
		tok.file = git.NewTokenFile(secret.Dir, run.Git.RepoURL)
		if err := tok.file.Write(run.Git.Token); err != nil {
			return failed("git token: " + err.Error()), ""
		}
		spec.Auth = tok.file
		r := x.newRenewer(l, run, tok, s, log)
		floor := time.Duration(0)
		// a token that is (nearly) out already is renewed before the clone; a failure that may pass goes on in the background
		if r.due() {
			switch r.try(ctx) {
			case giveUp:
				if ctx.Err() != nil {
					return protocol.Result{}, l.reason()
				}
				r.expires = nil
			case tryAgain:
				floor = x.RenewRetry
			}
		}
		defer r.start(floor)()
	}

	var ws *git.Workspace
	head := ""
	if run.Type == protocol.Manage {
		ws, head, err = x.checkouts(ctx, run, s)
	} else {
		ws, err = x.Git.Prepare(ctx, spec)
	}
	if ctx.Err() != nil {
		if ws != nil && (ws.Temporary || spec.Name == "run-"+run.ID) {
			x.Git.Remove(context.WithoutCancel(ctx), ws.Dir, x.Teardown)
		}
		return protocol.Result{}, l.reason()
	}
	if err != nil {
		return failed("working folder: " + err.Error()), ""
	}
	e.mu.Lock()
	e.dir = ws.Dir
	e.mu.Unlock()
	if ws.Temporary || spec.Name == "run-"+run.ID {
		defer x.Git.Remove(context.WithoutCancel(ctx), ws.Dir, x.Teardown)
	}
	s.add(protocol.Event{Kind: protocol.KindSystem, Text: "working in " + ws.Dir, At: time.Now().UTC()})
	// the variables of the project reach the setup and stop commands and the shell of a Claude Code agent (below), never the
	// environment of the CLI or the teardown (spec Projekt-Variablen 5)
	commandEnv := slices.Clone(ws.Env)
	for _, v := range run.Variables {
		commandEnv = append(commandEnv, v.Name+"="+v.Value)
	}
	// after every code run (also a failed, canceled or timed-out one) the app of the worktree stops, so idle strands cost
	// nothing; the folder is ours alone until `release` (one run per folder), the next setup starts the app again (WEBU-61)
	if !run.Light && run.StopCommand != nil && *run.StopCommand != "" {
		defer func() {
			// not canceled with the run (a canceled run must still stop its app), but short: the result waits for it
			stopCtx, cancel := context.WithTimeout(context.WithoutCancel(ctx), StopTimeout)
			defer cancel()
			out, err := hooks.Run(stopCtx, ws.Dir, *run.StopCommand, commandEnv)
			text := "stop: " + out
			if err != nil {
				text = "stop failed (limit " + StopTimeout.String() + "): " + err.Error()
			}
			s.add(protocol.Event{Kind: protocol.KindSystem, Text: adapters.Cut(redact.String(text), protocol.EventTextMax), At: time.Now().UTC()})
		}()
	}
	// every code run sets up its folder again (also an existing worktree): the command has to be repeatable
	if !run.Light && run.SetupCommand != nil && *run.SetupCommand != "" {
		out, err := hooks.Run(ctx, ws.Dir, *run.SetupCommand, commandEnv)
		if out != "" {
			s.add(protocol.Event{Kind: protocol.KindSystem, Text: adapters.Cut("setup: "+out, protocol.EventTextMax), At: time.Now().UTC()})
		}
		if ctx.Err() != nil {
			return protocol.Result{}, l.reason()
		}
		if err != nil {
			return failed("setup command: " + err.Error()), ""
		}
	}

	// local MCP servers start in the worktree of a code run, else in an empty folder: the worktree of a light run holds
	// a pull request, whose `.npmrc` or `node_modules` must not choose the code that runs with the key (spec MCP-Server 6)
	start := ws.Dir
	if run.Light {
		empty, err := mcpconfig.Folder()
		if err != nil {
			return failed("mcp folder: " + err.Error()), ""
		}
		defer empty.Remove()
		start = empty.Dir
	}
	private, err := mcpconfig.Write(run, start)
	if err != nil {
		return failed("mcp config: " + err.Error()), ""
	}
	defer private.Remove()
	for _, line := range private.Missing {
		s.add(protocol.Event{Kind: protocol.KindError, Text: line, At: time.Now().UTC()})
	}
	job := adapters.Job{Run: run, Binary: binary, Dir: ws.Dir, MCPConfig: private.Path, MCPServers: private.Servers, MCPEntries: private.Entries}
	// a light run may read its private folder (`--add-dir`): the MCP config with the keys stays in one of its own, the
	// system prompt and the prepared context go to another (spec MCP-Server 6)
	files := private
	if run.Light {
		if files, err = mcpconfig.Folder(); err != nil {
			return failed("private folder: " + err.Error()), ""
		}
		defer files.Remove()
	}
	if run.SystemPrompt != "" {
		if job.SystemPromptFile, err = files.Put("system-prompt.md", run.SystemPrompt); err != nil {
			return failed("system prompt: " + err.Error()), ""
		}
	}
	// the variables reach the shell of the agent through a file Claude Code sources before each Bash command, never the
	// environment of the CLI itself: one named like a variable it reads (`ANTHROPIC_API_KEY`) would switch its login (WEBU-192)
	shellEnv := ""
	if !run.Light && run.CLI == "claude" && len(run.Variables) > 0 {
		if shellEnv, err = private.Put("shell-env.sh", exports(run.Variables)); err != nil {
			return failed("shell variables: " + err.Error()), ""
		}
	}
	if run.CLI == "codex" {
		job.TokenEnv = RunTokenEnv
	}
	if machine, ok := adapter.(adapters.Machine); ok && len(job.MCPEntries) > 0 {
		taken := machine.Machine(ctx, job)
		var kept []mcpconfig.Entry
		for _, e := range job.MCPEntries {
			if slices.Contains(taken, e.Name) {
				s.add(protocol.Event{Kind: protocol.KindError, Text: "MCP server " + e.Name + ": " + run.CLI + " has one of the same name from this machine; the run goes on without the one of werkbuch", At: time.Now().UTC()})
				continue
			}
			kept = append(kept, e)
		}
		job.MCPEntries = kept
	}
	if run.Light {
		job.Private = files.Dir
		if head == "" {
			if head, err = x.prepareContext(ctx, files, ws, run.Type, spec.Base); err != nil {
				return failed("context: " + err.Error()), ""
			}
		}
		job.Run.Prompt = head + job.Run.Prompt
	}
	// the other repos the project lets it read: a light run reads them in its private folder, a code run in one of their own
	if run.Type != protocol.Manage && len(run.Repositories) > 0 {
		root := files.Dir
		if !run.Light {
			own, err := mcpconfig.Folder()
			if err != nil {
				return failed("read folder: " + err.Error()), ""
			}
			defer own.Remove()
			root = own.Dir
		}
		head, err := x.reads(ctx, run, filepath.Join(root, "repos"), s)
		if err != nil {
			return failed("read repos: " + err.Error()), ""
		}
		job.Run.Prompt = head + job.Run.Prompt
	}
	// a code run of a CLI that takes messages while it runs is steered by comments (WEBU-95)
	steerer, steered := adapter.(adapters.Steering)
	steered = steered && !run.Light
	cmd := adapter.Command(job)
	stream := adapter.Stream()
	var counted adapters.CountingStream
	if steered {
		cmd = steerer.SteerCommand(job)
		counted = steerer.SteerStream()
		stream = counted
	}
	if expecting, ok := stream.(adapters.Expecting); ok {
		expecting.Expect(job.MCPServers)
	}
	// a light run pushes nothing: the token is the runner's for clone and fetch; its CLI gets neither file nor gh of the
	// run, and git and gh fail closed instead of using the logins of the machine (A531)
	cmd.Env = append(os.Environ(), ws.Env...)
	if run.Light {
		empty, err := mcpconfig.Folder()
		if err != nil {
			return failed("gh: " + err.Error()), ""
		}
		defer empty.Remove()
		cmd.Env = append(withoutGitAuth(os.Environ()), git.ClosedEnv(empty.Dir)...)
	}
	// the first `npx` of a local server downloads its package: Claude Code waits 30 s for a server by default
	if private.Local > 0 && os.Getenv("MCP_TIMEOUT") == "" {
		cmd.Env = append(cmd.Env, "MCP_TIMEOUT="+MCPStartTimeout)
	}
	cmd.Env = append(cmd.Env,
		"WERKBUCH_RUN_ID="+run.ID,
		"GIT_AUTHOR_NAME="+run.CommitIdentity.Name, "GIT_AUTHOR_EMAIL="+run.CommitIdentity.Email,
		"GIT_COMMITTER_NAME="+run.CommitIdentity.Name, "GIT_COMMITTER_EMAIL="+run.CommitIdentity.Email,
	)
	if run.CLI == "claude" {
		// no background tasks (Bash in the background, Monitor): they wake the session after its result (WEBU-55)
		cmd.Env = append(cmd.Env, "CLAUDE_CODE_DISABLE_BACKGROUND_TASKS=1")
	}
	if shellEnv != "" {
		cmd.Env = append(cmd.Env, "CLAUDE_ENV_FILE="+shellEnv)
	}
	if job.TokenEnv != "" {
		cmd.Env = append(cmd.Env, job.TokenEnv+"="+run.Werkbuch.Token)
	}
	if environ, ok := adapter.(adapters.Environ); ok {
		cmd.Env = append(cmd.Env, environ.Env(job)...)
	}
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	// stdout and stderr are pipes of their own (files, no copying in os/exec): Wait ends with the CLI, never waits for
	// a descendant that keeps them open
	out, in, err := os.Pipe()
	if err != nil {
		return failed(err.Error()), ""
	}
	errOut, errIn, err := os.Pipe()
	if err != nil {
		out.Close()
		in.Close()
		return failed(err.Error()), ""
	}
	closeAll := func() { out.Close(); in.Close(); errOut.Close(); errIn.Close() }
	cmd.Stdout, cmd.Stderr = in, errIn
	var stdin, stdinW *os.File
	if steered {
		if stdin, stdinW, err = os.Pipe(); err != nil {
			closeAll()
			return failed(err.Error()), ""
		}
		cmd.Stdin = stdin
		defer stdinW.Close()
		closeIn := closeAll
		closeAll = func() { closeIn(); stdin.Close() }
	}
	stderr := &tail{max: 8192}
	if ctx.Err() != nil {
		closeAll()
		return protocol.Result{}, l.reason()
	}
	if err := cmd.Start(); err != nil {
		closeAll()
		return failed("start " + run.CLI + ": " + err.Error()), ""
	}
	in.Close()
	errIn.Close()
	var box *inbox
	if steered {
		stdin.Close()
		box = newInbox(stdinW, job.Run.Prompt, steerer.Message)
		e.steer(box)
		defer box.close()
	}
	pid := cmd.Process.Pid
	if err := procs.Note(x.Procs, run.ID, pid); err != nil {
		log.Warn("no record of the cli", "err", err)
	}
	defer procs.Forget(x.Procs, run.ID)
	e.set("running")
	log.Info("cli started", "cli", run.CLI, "model", run.Model, "dir", ws.Dir, "resume", run.SessionID() != "")

	var finished sync.Once
	finishedCh := make(chan struct{}) // the first result of the CLI is in: the run ends there
	read := make(chan struct{})
	readErr := make(chan struct{})
	go func() {
		defer close(read)
		sc := bufio.NewScanner(out)
		sc.Buffer(make([]byte, 64*1024), 16*1024*1024)
		results := 0
		for sc.Scan() {
			if box != nil && box.ended() {
				continue // a steered run ended: a late wake-up of the session changes nothing (WEBU-55)
			}
			s.add(stream.Feed(sc.Bytes())...)
			// a steered run ends at a result after the CLI took every message (standard input closes then)
			ended := box == nil && stream.Done()
			if box != nil && counted.Results() > results {
				results = counted.Results()
				ended = box.answered(counted.Taken())
			}
			if ended {
				finished.Do(func() { close(finishedCh) })
			}
		}
	}()
	go func() {
		defer close(readErr)
		io.Copy(stderr, errOut)
	}()
	waited := make(chan error, 1)
	exited := make(chan struct{})
	go func() {
		err := cmd.Wait()
		close(exited)
		drain := time.After(Drain)
		for _, done := range []chan struct{}{read, readErr} {
			select {
			case <-done:
			case <-drain:
			}
		}
		out.Close()
		errOut.Close()
		<-read
		<-readErr
		waited <- err
	}()

	// the reason is fixed when the CLI ends: a cancel or time limit after its own end changes nothing, only a run
	// werkbuch gave away stays unreported
	stoppedBy := ""
	endedByResult := false
	select {
	case <-exited:
	case <-finishedCh:
		endedByResult = true
	case <-l.decided:
		stoppedBy = l.reason()
		e.set("stopping")
		procs.Stop(pid, x.Grace, func() bool {
			select {
			case <-exited:
				return true
			default:
				return false
			}
		})
	}
	// what the CLI left running in its group (a dev server started with &) goes with it
	procs.Stop(pid, GroupGrace, func() bool { return syscall.Kill(-pid, 0) != nil })
	exitErr := <-waited
	if endedByResult {
		exitErr = nil // also if the CLI had exited with a code by itself: a final result decides (outcome.IsError still fails the run); the signal that ended the CLI after its result is no failure
	}
	if l.reason() == replaced {
		stoppedBy = replaced
	}
	if r := stoppedBy; r != "" {
		o := stream.Outcome()
		res := protocol.Result{Usage: o.Usage}
		if o.SessionID != "" {
			res.SessionID = &o.SessionID
		}
		return res, r
	}

	outcome := stream.Outcome()
	for _, server := range outcome.Werkbuch {
		if x.Werkbuch != nil {
			x.Werkbuch(server)
		}
	}
	res := protocol.Result{Status: protocol.Succeeded, Usage: outcome.Usage}
	if outcome.SessionID != "" {
		id := outcome.SessionID
		res.SessionID = &id
	}
	if exitErr != nil || outcome.IsError {
		msg := outcome.Error
		if msg == "" {
			msg = strings.TrimSpace(stderr.String())
		}
		if msg == "" && exitErr != nil {
			msg = exitErr.Error()
		}
		f := failed(run.CLI + ": " + msg)
		f.SessionID, f.Usage = res.SessionID, res.Usage
		// werkbuch tries a transient error again later (WEBU-96); a CLI that ended without an error result is permanent
		kind := protocol.Permanent
		if outcome.IsError && outcome.Transient {
			kind, f.RetryAfter = protocol.Transient, outcome.RetryAfter
		}
		f.ErrorKind = &kind
		return f, ""
	}
	x.complete(context.WithoutCancel(ctx), &res, run, ws, outcome)
	return res, ""
}

// checkouts brings the checkouts of a round up to date with the token of each repo, each in a private folder of its
// own that goes right after (spec Klaus 8.2: the round never sees a token), and returns the head of the prompt that
// names them. A repo that fails is a line of the log; the round reads the others.
func (x *Executor) checkouts(ctx context.Context, run protocol.Run, s *sender) (*git.Workspace, string, error) {
	list, done, err := checkoutsOf(run.Repositories, func(repo protocol.Repository) string { return repo.Project.Identifier })
	defer done()
	if err != nil {
		return nil, "", err
	}
	ws, problems, err := x.Git.Checkouts(ctx, list)
	reportCheckouts(s, problems)
	if err != nil {
		return nil, "", err
	}
	lines := ""
	for _, c := range x.Git.ListCheckouts(ctx) {
		for _, repo := range run.Repositories {
			if repo.Project.Identifier == c.Name {
				lines += "- " + c.Name + "/: " + repo.FullName + " at " + repo.DefaultBranch + " (" + c.Head + ")\n"
			}
		}
	}
	if lines == "" {
		return ws, "", nil
	}
	return ws, "Your working folder holds a read-only checkout of the default branch of each of these projects (read, search and `git log` there; nothing in it can be written, pushed or fetched):\n" + lines + "\n", nil
}

// reads clones the other repos a run of the project may read (WEBU-301) into root with their reading token, which the
// run never sees, and returns the head of the prompt that names them. A repo that fails is a line of the log; the run
// goes on without it. git of a code run answers github.com with the token of its own repo only: a push from there fails.
func (x *Executor) reads(ctx context.Context, run protocol.Run, root string, s *sender) (string, error) {
	list, done, err := checkoutsOf(run.Repositories, func(repo protocol.Repository) string { return path.Base(repo.FullName) })
	defer done()
	if err != nil {
		return "", err
	}
	names, problems := x.Git.ReadCheckouts(ctx, root, list)
	reportCheckouts(s, problems)
	lines := ""
	for _, repo := range run.Repositories {
		if slices.Contains(names, path.Base(repo.FullName)) {
			lines += "- " + filepath.Join(root, path.Base(repo.FullName)) + ": " + repo.FullName + " at " + repo.DefaultBranch + "\n"
		}
	}
	if lines == "" {
		return "", nil
	}
	return "The runner cloned these other repos of the account for you to read (read, search and `git log` there; they are not the repo of this run, and nothing can be pushed to them):\n" + lines + "\n", nil
}

// checkoutsOf turns the repos of a claim into checkouts, each token in a private folder of its own; done removes them.
func checkoutsOf(repos []protocol.Repository, name func(protocol.Repository) string) ([]git.Checkout, func(), error) {
	var list []git.Checkout
	var secrets []*mcpconfig.File
	done := func() {
		for _, secret := range secrets {
			secret.Remove()
		}
	}
	for _, repo := range repos {
		c := git.Checkout{Name: name(repo), Repo: repo.RepoURL, Branch: repo.DefaultBranch}
		if repo.Token != "" {
			secret, err := mcpconfig.Folder()
			if err != nil {
				return nil, done, err
			}
			secrets = append(secrets, secret)
			c.Auth = git.NewTokenFile(secret.Dir, repo.RepoURL)
			if err := c.Auth.Write(repo.Token); err != nil {
				c.Hold = fmt.Errorf("git token: %w", err)
			}
		}
		list = append(list, c)
	}
	return list, done, nil
}

// reportCheckouts names every repo that could not be checked out in the log of the run.
func reportCheckouts(s *sender, problems []error) {
	for _, p := range problems {
		s.add(protocol.Event{Kind: protocol.KindError, Text: adapters.Cut(redact.String("checkout "+p.Error()), protocol.EventTextMax), At: time.Now().UTC()})
	}
}

// prepareContext writes what a light run would ask git for into its private folder (it has no shell, A493) and returns
// the head of the prompt that names the files.
func (x *Executor) prepareContext(ctx context.Context, private *mcpconfig.File, ws *git.Workspace, kind, base string) (string, error) {
	files := x.Git.Context(ctx, ws, kind, base)
	if len(files) == 0 {
		return "", nil
	}
	names := make([]string, 0, len(files))
	for name := range files {
		names = append(names, name)
	}
	sort.Strings(names)
	head := "The runner prepared these files for this run (read them with the Read tool; there is no shell):\n"
	for _, name := range names {
		path, err := private.Put(name, files[name])
		if err != nil {
			return "", err
		}
		head += "- " + path + "\n"
	}
	return head + "\n", nil
}

var (
	verdictLine = regexp.MustCompile("(?im)^[\\s>*_#`-]*verdict\\b[\\s*_`]*[:=-]?[\\s*_`]*(approved?|changes)\\b")
	verdictLead = regexp.MustCompile("(?im)^[\\s>*_#`-]*(approved?|changes)\\b")
)

// Verdict reads the verdict of a review out of its answer: an explicit line `Verdict: approve|approved|changes` first,
// else the first line that starts with one of the words (Markdown marks allowed), else none (A498).
func Verdict(answer string) string {
	m := verdictLine.FindStringSubmatch(answer)
	if m == nil {
		m = verdictLead.FindStringSubmatch(answer)
	}
	if m == nil {
		return ""
	}
	if v := strings.ToLower(m[1]); v != "changes" {
		return "approve"
	}
	return "changes"
}

func (x *Executor) complete(ctx context.Context, res *protocol.Result, run protocol.Run, ws *git.Workspace, o adapters.Outcome) {
	answer := redact.String(o.Answer)
	switch {
	case run.Type == protocol.Review:
		v := Verdict(answer)
		if v == "" {
			*res = failed("the review gave no verdict (approve or changes)")
			return
		}
		text := adapters.Cut(answer, protocol.TextMax)
		res.Verdict, res.Text = &v, &text
	case run.Light:
		// light work answers in a comment (spec Agenten 6.3)
		text := adapters.Cut(answer, protocol.TextMax)
		res.Text = &text
	default:
		// werkbuch reads the state of the item, not the answer (spec Agenten 7.2)
		if answer != "" {
			// the full answer may become the comment at the item (a question, waiting, closed), the summary is for lists (WEBU-89)
			summary, text := adapters.Cut(answer, protocol.SummaryMax), adapters.Cut(answer, protocol.TextMax)
			res.Summary, res.Text = &summary, &text
		}
		if head := x.Git.Head(ctx, ws); head != "" && head != ws.StartHead {
			res.Commit = &head
		}
	}
}

// deliver sends the log that still waits (flush), then the result, until werkbuch takes it, refuses it, or Retry is
// spent; the lease beats meanwhile. The log goes first: werkbuch takes no lines of a run that ended.
func (x *Executor) deliver(ctx context.Context, id string, res protocol.Result, flush func() bool, log *slog.Logger) bool {
	until := time.Now().Add(x.Retry)
	wait := 500 * time.Millisecond
	for {
		err := errLogWaits
		if flush() {
			err = x.Client.Result(context.WithoutCancel(ctx), id, res)
		}
		if err == nil {
			return true
		}
		if !transient(err) {
			log.Warn("result refused", "err", err)
			return false
		}
		if time.Now().After(until) {
			log.Error("result not delivered", "err", err)
			return false
		}
		log.Warn("result failed, again", "err", err)
		time.Sleep(wait)
		if wait < 15*time.Second {
			wait *= 2
		}
	}
}

// errLogWaits stands for a log werkbuch could not take yet: the result waits for it.
var errLogWaits = errors.New("the log waits for werkbuch")

// transient says whether werkbuch may take it later: no answer, 5xx, 429 or a bare 404 (a proxy without its route
// while werkbuch restarts); any other problem is a refusal.
func transient(err error) bool {
	var p *client.ProblemError
	return !errors.As(err, &p) || p.Status >= 500 || p.Status == 429 || p.Status == http.StatusNotFound && p.Reason == ""
}

// tail keeps the end of what is written to it.
type tail struct {
	mu  sync.Mutex
	max int
	buf []byte
}

func (t *tail) Write(p []byte) (int, error) {
	t.mu.Lock()
	defer t.mu.Unlock()
	t.buf = append(t.buf, p...)
	if len(t.buf) > t.max {
		t.buf = t.buf[len(t.buf)-t.max:]
	}
	return len(p), nil
}

func (t *tail) String() string {
	t.mu.Lock()
	defer t.mu.Unlock()
	return string(t.buf)
}

// withoutGitAuth drops what an environment of the daemon (or of a run it sits in) may hold of git's credential setup,
// so a light run sees only ClosedEnv: GIT_CONFIG_COUNT/KEY_n/VALUE_n entries and the token file.
func withoutGitAuth(env []string) []string {
	var out []string
	for _, kv := range env {
		if strings.HasPrefix(kv, git.TokenFileEnv+"=") || strings.HasPrefix(kv, "GIT_CONFIG_COUNT=") || strings.HasPrefix(kv, "GIT_CONFIG_PARAMETERS=") ||
			strings.HasPrefix(kv, "GIT_CONFIG_KEY_") || strings.HasPrefix(kv, "GIT_CONFIG_VALUE_") {
			continue
		}
		out = append(out, kv)
	}
	return out
}

// exports is a shell script that exports the variables, each value in single quotes (a value has no NUL).
func exports(vars []protocol.NameValue) string {
	var b strings.Builder
	for _, v := range vars {
		b.WriteString("export " + v.Name + "='" + strings.ReplaceAll(v.Value, "'", `'\''`) + "'\n")
	}
	return b.String()
}
