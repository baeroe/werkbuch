package git

import (
	"context"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"time"
)

// Checkouts is the folder of the rounds of the manager (spec Klaus 8.2) under the data folder: one clone per project,
// named by its identifier, detached at the default branch. It stays between rounds; every round fetches only what is
// new, and between rounds nothing in it may be written.
const Checkouts = "checkouts"

// Checkout is one repo a round reads.
type Checkout struct {
	Name   string     // the folder: the identifier of the project
	Repo   string     // URL or local path, the remote of the clone (never with a token)
	Branch string     // the default branch
	Auth   *TokenFile // the reading token of its installation, nil without one
	// Hold is why it cannot be fetched now (its token): it stays as it is and is one of the problems
	Hold error
}

// CheckoutsDir is the folder of the checkouts.
func (m *Manager) CheckoutsDir() string { return filepath.Join(m.Data, Checkouts) }

// Checkouts brings the checkouts of a round up to date: the first round clones, later ones fetch; each is reset to
// `origin/<branch>` (also what a round left there), one the list no longer names stays until it was not fetched for
// KeepFor (werkbuch leaves a project out between strands or while GitHub fails), and in the end nothing in
// the folder is writable. A repo that fails stays as it was and is one of the problems; err is what leaves the folder
// unusable or writable (the round must not start then).
func (m *Manager) Checkouts(ctx context.Context, list []Checkout) (ws *Workspace, problems []error, err error) {
	root := m.CheckoutsDir()
	if err := os.MkdirAll(root, 0o700); err != nil {
		return nil, nil, err
	}
	if err := writable(root); err != nil {
		return nil, nil, err
	}
	// whatever happened, the folder is read-only again before the round sees it
	defer func() {
		if e := readOnly(root); e != nil && err == nil {
			ws, err = nil, fmt.Errorf("checkouts read-only: %w", e)
		}
	}()

	named := map[string]bool{}
	for _, c := range list {
		name, err := Name(c.Name)
		if err == nil {
			err = m.ValidBranch(ctx, c.Branch)
		}
		if err == nil && named[name] {
			err = fmt.Errorf("a second repo for %s", name)
		}
		if err != nil {
			problems = append(problems, fmt.Errorf("%s: %w", c.Name, err))
			continue
		}
		named[name] = true
		if c.Hold != nil {
			problems = append(problems, fmt.Errorf("%s: %w", name, c.Hold))
			continue
		}
		if err := m.checkout(ctx, filepath.Join(root, name), c); err != nil {
			problems = append(problems, fmt.Errorf("%s: %w", name, err))
		}
	}
	entries, err := os.ReadDir(root)
	if err != nil {
		return nil, problems, err
	}
	fetched := map[string]time.Time{}
	for _, c := range m.ListCheckouts(ctx) {
		fetched[c.Name] = c.Fetched
	}
	for _, e := range entries {
		at, kept := fetched[e.Name()]
		if named[e.Name()] || kept && time.Since(at) < KeepFor {
			continue
		}
		if err := os.RemoveAll(filepath.Join(root, e.Name())); err != nil {
			return nil, problems, err
		}
	}
	return &Workspace{Dir: root}, problems, nil
}

// ReadCheckouts clones the other repos a run may read (WEBU-301) into root, a folder of the run that goes with it: one
// folder per repo, named by Checkout.Name, detached at its default branch. A repo that fails is one of the problems,
// the others are read; names are the folders that worked, in the order of the list.
func (m *Manager) ReadCheckouts(ctx context.Context, root string, list []Checkout) (names []string, problems []error) {
	for _, c := range list {
		name, err := Name(c.Name)
		if err == nil {
			err = m.ValidBranch(ctx, c.Branch)
		}
		if err == nil {
			err = c.Hold
		}
		if err == nil {
			err = os.MkdirAll(root, 0o700)
		}
		if err == nil {
			err = m.checkout(ctx, filepath.Join(root, name), c)
		}
		if err != nil {
			problems = append(problems, fmt.Errorf("%s: %w", c.Name, err))
			continue
		}
		names = append(names, name)
	}
	return names, problems
}

// checkout clones or fetches one repo and resets it to the default branch.
func (m *Manager) checkout(ctx context.Context, dir string, c Checkout) error {
	env := c.Auth.Env()
	if _, err := os.Stat(filepath.Join(dir, ".git")); err != nil {
		tmp := dir + ".tmp"
		os.RemoveAll(tmp)
		if _, err := m.run(ctx, env, "", "clone", "--quiet", "--no-checkout", "--", c.Repo, tmp); err != nil {
			os.RemoveAll(tmp)
			return err
		}
		// gc after a fetch runs in the foreground: in the background it would write while the folder turns read-only
		for _, key := range []string{"gc.autoDetach", "maintenance.autoDetach"} {
			if _, err := m.run(ctx, nil, tmp, "config", key, "false"); err != nil {
				os.RemoveAll(tmp)
				return err
			}
		}
		os.RemoveAll(dir)
		if err := os.Rename(tmp, dir); err != nil {
			return err
		}
	} else {
		// the URL may have changed in werkbuch; it has no token in it either way
		if _, err := m.run(ctx, nil, dir, "remote", "set-url", "origin", c.Repo); err != nil {
			return err
		}
		if _, err := m.run(ctx, env, dir, "fetch", "--quiet", "--prune", "origin"); err != nil {
			return err
		}
	}
	if _, err := m.run(ctx, nil, dir, "checkout", "--quiet", "--force", "--detach", "origin/"+c.Branch); err != nil {
		return err
	}
	_, err := m.run(ctx, nil, dir, "clean", "-ffdxq")
	return err
}

// writable gives the owner write on every folder and file under root again (the runner fetches and removes there).
func writable(root string) error {
	return chmodAll(root, func(mode fs.FileMode) fs.FileMode { return mode | 0o200 })
}

// readOnly takes write from everyone on every folder and file under root.
func readOnly(root string) error {
	return chmodAll(root, func(mode fs.FileMode) fs.FileMode { return mode &^ 0o222 })
}

// chmodAll changes every folder and file under root, never through a symlink (one of a repo may point anywhere).
func chmodAll(root string, change func(fs.FileMode) fs.FileMode) error {
	return filepath.WalkDir(root, func(path string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if d.Type()&fs.ModeSymlink != 0 {
			return nil
		}
		info, err := d.Info()
		if err != nil {
			return err
		}
		// a folder keeps read and search for its owner, so the walk goes on below it
		mode := change(info.Mode().Perm())
		if d.IsDir() {
			mode |= 0o500
		}
		if mode == info.Mode().Perm() {
			return nil
		}
		return os.Chmod(path, mode)
	})
}

// CheckoutInfo is what doctor shows of a checkout.
type CheckoutInfo struct {
	Name    string
	Head    string    // short commit, "" when git cannot read it
	Fetched time.Time // the last fetch (or the clone), zero unknown
}

// ListCheckouts names the checkouts under the data folder, by name (as ReadDir sorts).
func (m *Manager) ListCheckouts(ctx context.Context) []CheckoutInfo {
	entries, _ := os.ReadDir(m.CheckoutsDir())
	var out []CheckoutInfo
	for _, e := range entries {
		dir := filepath.Join(m.CheckoutsDir(), e.Name())
		if !e.IsDir() || filepath.Ext(e.Name()) == ".tmp" {
			continue
		}
		info := CheckoutInfo{Name: e.Name()}
		info.Head, _ = m.run(ctx, nil, dir, "rev-parse", "--short", "HEAD")
		// git writes FETCH_HEAD on every fetch, the clone leaves the time of its packed refs
		for _, f := range []string{"FETCH_HEAD", "packed-refs", "HEAD"} {
			if st, err := os.Stat(filepath.Join(dir, ".git", f)); err == nil {
				info.Fetched = st.ModTime()
				break
			}
		}
		out = append(out, info)
	}
	return out
}
