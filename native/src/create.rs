//! --create: writes a directory as an uncompressed tar that extraction accepts on every platform.
//!
//! Entries are sorted and carry no timestamps or owners, so the same tree always gives the same bytes. Anything
//! extraction would reject on some platform fails the whole archive rather than being skipped.
//!
//! The tree may be changed by someone else meanwhile: nothing is read through a path that could have been
//! swapped for a symlink since it was checked, see enter() and open_file().

use super::*;
use std::io::BufWriter;

type Res<T> = Result<T, (i32, String)>;

/* tar numbers are 11 octal digits; base-256 is not supported by extraction either */
const MAX_SIZE: u64 = (1 << 33) - 1;

fn io_err(what: &str, rel: &[u8], e: &io::Error) -> (i32, String) {
    (
        EXIT_IO,
        format!("cannot {} {}: {}", what, lossy(rel), err_str(e)),
    )
}

fn unsafe_entry(rel: &[u8], why: &str) -> (i32, String) {
    (
        EXIT_INVALID,
        format!("unsafe entry \"{}\": {}", printable(rel), why),
    )
}

fn changed(rel: &[u8]) -> (i32, String) {
    let name = if rel.is_empty() {
        "the source directory".to_string()
    } else {
        lossy(rel)
    };
    (EXIT_IO, format!("{name} changed while being archived"))
}

#[cfg(unix)]
fn same_file(a: &fs::Metadata, b: &fs::Metadata) -> bool {
    use std::os::unix::fs::MetadataExt;
    a.dev() == b.dev() && a.ino() == b.ino()
}

/// Opens the regular file m was read from, None if the path leads to something else by now.
#[cfg(unix)]
fn open_file(path: &Path, m: &fs::Metadata) -> io::Result<Option<(File, fs::Metadata)>> {
    let f = File::open(path)?;
    let fm = f.metadata()?;
    Ok((fm.is_file() && same_file(m, &fm)).then_some((f, fm)))
}

#[cfg(windows)]
fn open_file(path: &Path, _m: &fs::Metadata) -> io::Result<Option<(File, fs::Metadata)>> {
    use std::os::windows::fs::OpenOptionsExt;
    /* FILE_FLAG_OPEN_REPARSE_POINT opens a link itself rather than what it points to */
    let f = OpenOptions::new()
        .read(true)
        .custom_flags(0x0020_0000)
        .open(path)?;
    let fm = f.metadata()?;
    Ok((fm.is_file() && !is_link(&fm)).then_some((f, fm)))
}

/// Makes the directory m was read from the working directory and returns the path to walk it by, None if the
/// path leads elsewhere by now. Everything below is then reached from the directory itself, whatever happens
/// to the path leading to it.
#[cfg(unix)]
fn enter(path: &Path, m: &fs::Metadata) -> io::Result<Option<PathBuf>> {
    std::env::set_current_dir(path)?;
    Ok(same_file(m, &fs::metadata(".")?).then(|| PathBuf::from(".")))
}

/// back to the parent, false if the directory was moved and ".." is no longer it
#[cfg(unix)]
fn leave(parent: &fs::Metadata) -> io::Result<bool> {
    std::env::set_current_dir("..")?;
    Ok(same_file(parent, &fs::metadata(".")?))
}

/// std has no file identity on Windows: directories are walked by path
#[cfg(windows)]
fn enter(path: &Path, _m: &fs::Metadata) -> io::Result<Option<PathBuf>> {
    Ok(Some(path.to_path_buf()))
}

#[cfg(windows)]
fn leave(_parent: &fs::Metadata) -> io::Result<bool> {
    Ok(true)
}

#[cfg(unix)]
fn name_bytes(n: &std::ffi::OsStr) -> Option<Vec<u8>> {
    use std::os::unix::ffi::OsStrExt;
    Some(n.as_bytes().to_vec())
}

#[cfg(windows)]
fn name_bytes(n: &std::ffi::OsStr) -> Option<Vec<u8>> {
    n.to_str().map(|s| s.replace('\\', "/").into_bytes())
}

fn octal(f: &mut [u8], v: u64) {
    let s = format!("{:0w$o}", v, w = f.len() - 1);
    f[..s.len()].copy_from_slice(s.as_bytes());
}

fn pax_record(out: &mut Vec<u8>, key: &str, value: &[u8]) {
    /* the length counts its own digits */
    let base = key.len() + value.len() + 3;
    let mut n = base + 1;
    while n.to_string().len() + base != n {
        n += 1;
    }
    out.extend_from_slice(format!("{n} {key}=").as_bytes());
    out.extend_from_slice(value);
    out.push(b'\n');
}

fn raw_header(
    w: &mut impl Write,
    name: &[u8],
    typ: u8,
    mode: u64,
    size: u64,
    link: &[u8],
) -> io::Result<()> {
    let mut h = [0u8; 512];
    h[..name.len()].copy_from_slice(name);
    octal(&mut h[100..108], mode);
    octal(&mut h[108..116], 0);
    octal(&mut h[116..124], 0);
    octal(&mut h[124..136], size);
    octal(&mut h[136..148], 0);
    h[156] = typ;
    h[157..157 + link.len()].copy_from_slice(link);
    h[257..263].copy_from_slice(b"ustar\0");
    h[263..265].copy_from_slice(b"00");
    h[148..156].fill(b' ');
    let sum: u64 = h.iter().map(|&c| u64::from(c)).sum();
    octal(&mut h[148..155], sum);
    w.write_all(&h)
}

fn pad(w: &mut impl Write, n: u64) -> io::Result<()> {
    w.write_all(&[0u8; 512][..((512 - n % 512) % 512) as usize])
}

/// a header, preceded by a pax header when the name or link target does not fit
fn header(
    w: &mut impl Write,
    name: &[u8],
    typ: u8,
    mode: u64,
    size: u64,
    link: &[u8],
) -> io::Result<()> {
    let mut pax = Vec::new();
    if name.len() > 100 {
        pax_record(&mut pax, "path", name);
    }
    if link.len() > 100 {
        pax_record(&mut pax, "linkpath", link);
    }
    if !pax.is_empty() {
        raw_header(w, b"././@PaxHeader", b'x', 0o644, pax.len() as u64, b"")?;
        w.write_all(&pax)?;
        pad(w, pax.len() as u64)?;
    }
    raw_header(
        w,
        &name[..name.len().min(100)],
        typ,
        mode,
        size,
        &link[..link.len().min(100)],
    )
}

/// names extraction accepts everywhere: its Windows rules, and UTF-8 for Windows paths
fn portable_entry(rel: &[u8]) -> Res<()> {
    let n = normalize_entry(rel, true).map_err(|why| unsafe_entry(rel, why))?;
    if n != rel {
        return Err(unsafe_entry(rel, "not a normalized path"));
    }
    if std::str::from_utf8(rel).is_err() {
        return Err(unsafe_entry(rel, "invalid UTF-8"));
    }
    Ok(())
}

fn check_link(rel: &[u8], target: &[u8]) -> Res<()> {
    /* a drive or UNC prefix is absolute on Windows */
    if !valid_link_target(target) || target.contains(&b':') || std::str::from_utf8(target).is_err()
    {
        return Err((
            EXIT_INVALID,
            format!(
                "unsafe symlink \"{}\" -> \"{}\"",
                printable(rel),
                printable(target)
            ),
        ));
    }
    Ok(())
}

/// without symlinks to follow, only check that the target stays inside lexically
#[cfg(windows)]
fn link_stays_inside_lexically(rel: &[u8], target: &[u8]) -> bool {
    let mut depth = rel.iter().filter(|&&c| c == b'/').count();
    for comp in target.split(|&c| c == b'/') {
        match comp {
            b"" | b"." => {}
            b".." if depth == 0 => return false,
            b".." => depth -= 1,
            _ => depth += 1,
        }
    }
    true
}

/// Names that only differ by case are one file on Windows and macOS. Only ASCII is folded, like the PHP writer.
fn check_case(rel: &[u8], entries: &[(Vec<u8>, PathBuf)]) -> Res<()> {
    let mut folded: Vec<(Vec<u8>, &[u8])> = entries
        .iter()
        .map(|(n, _)| (n.to_ascii_lowercase(), &n[..]))
        .collect();
    folded.sort();
    for pair in folded.windows(2) {
        if pair[0].0 == pair[1].0 {
            let mut name = rel.to_vec();
            if !name.is_empty() {
                name.push(b'/');
            }
            name.extend_from_slice(pair[1].1);
            return Err(unsafe_entry(
                &name,
                &format!("differs only by case from \"{}\"", printable(pair[0].1)),
            ));
        }
    }
    Ok(())
}

struct Walk<'a, W: Write> {
    w: &'a mut W,
    rel: Vec<u8>,
    links: Vec<Link>,
    case_sensitive: bool,
}

impl<W: Write> Walk<'_, W> {
    /// dir is the directory me was read from, see enter()
    fn dir(&mut self, dir: &Path, me: &fs::Metadata) -> Res<()> {
        let rd = fs::read_dir(dir).map_err(|e| io_err("read directory", &self.rel, &e))?;
        let mut entries = Vec::new();
        for e in rd {
            let e = e.map_err(|e| io_err("read directory", &self.rel, &e))?;
            let Some(name) = name_bytes(&e.file_name()) else {
                return Err(unsafe_entry(
                    &e.file_name().to_string_lossy().into_owned().into_bytes(),
                    "invalid UTF-16",
                ));
            };
            entries.push((name, e.path()));
        }
        entries.sort();
        if !self.case_sensitive {
            check_case(&self.rel, &entries)?;
        }
        for (name, path) in entries {
            let len = self.rel.len();
            if !self.rel.is_empty() {
                self.rel.push(b'/');
            }
            self.rel.extend_from_slice(&name);
            self.entry(&path, me)?;
            self.rel.truncate(len);
        }
        Ok(())
    }

    fn entry(&mut self, path: &Path, parent: &fs::Metadata) -> Res<()> {
        let rel = &self.rel[..];
        portable_entry(rel)?;
        let m = fs::symlink_metadata(path).map_err(|e| io_err("read", rel, &e))?;
        if is_link(&m) {
            let t = fs::read_link(path).map_err(|e| io_err("read symlink", rel, &e))?;
            let t = name_bytes(t.as_os_str()).unwrap_or_default();
            check_link(rel, &t)?;
            header(self.w, rel, b'2', 0o777, 0, &t).map_err(|e| io_err("write", rel, &e))?;
            self.links.push(Link {
                rel: rel.to_vec(),
                target: t,
                created: false,
            });
        } else if m.is_dir() {
            let mut name = rel.to_vec();
            name.push(b'/');
            header(self.w, &name, b'5', 0o755, 0, b"").map_err(|e| io_err("write", rel, &e))?;
            let sub = enter(path, &m)
                .map_err(|e| io_err("read directory", rel, &e))?
                .ok_or_else(|| changed(rel))?;
            self.dir(&sub, &m)?;
            if !leave(parent).map_err(|e| io_err("read directory", &self.rel, &e))? {
                return Err(changed(&self.rel));
            }
        } else if m.is_file() {
            let (mut f, m) = open_file(path, &m)
                .map_err(|e| io_err("open", rel, &e))?
                .ok_or_else(|| changed(rel))?;
            let size = m.len();
            if size > MAX_SIZE {
                return Err(unsafe_entry(rel, "file too large"));
            }
            #[cfg(unix)]
            let exec = {
                use std::os::unix::fs::PermissionsExt;
                m.permissions().mode() & 0o111 != 0
            };
            #[cfg(windows)]
            let exec = false;
            header(
                self.w,
                rel,
                b'0',
                if exec { 0o755 } else { 0o644 },
                size,
                b"",
            )
            .map_err(|e| io_err("write", rel, &e))?;
            let n =
                io::copy(&mut (&mut f).take(size), self.w).map_err(|e| io_err("read", rel, &e))?;
            if n != size {
                return Err(changed(rel));
            }
            pad(self.w, n).map_err(|e| io_err("write", rel, &e))?;
        } else {
            return Err(unsafe_entry(rel, "unsupported file type"));
        }
        Ok(())
    }
}

fn archive(w: &mut impl Write, src: &Path, case_sensitive: bool) -> Res<()> {
    let m = fs::metadata(src).map_err(|e| io_err("read directory", b"", &e))?;
    let root = enter(src, &m)
        .map_err(|e| io_err("read directory", b"", &e))?
        .ok_or_else(|| changed(b""))?;
    let mut walk = Walk {
        w: &mut *w,
        rel: Vec::new(),
        links: Vec::new(),
        case_sensitive,
    };
    walk.dir(&root, &m)?;
    let links = walk.links;
    /* the same check extraction makes, on the source tree */
    #[cfg(unix)]
    {
        let mut ctx = Ctx {
            /* enter() left us in the source directory */
            dest: b".".to_vec(),
            last_parent: None,
            dirs: HashMap::new(),
            links,
            link_steps: 0,
            link_through_file: false,
        };
        for i in 0..ctx.links.len() {
            if !ctx.link_stays_inside(i) {
                let l = &ctx.links[i];
                return Err((
                    EXIT_INVALID,
                    format!(
                        "unsafe symlink \"{}\" -> \"{}\": {}",
                        lossy(&l.rel),
                        lossy(&l.target),
                        if ctx.link_through_file {
                            "leads through a file"
                        } else {
                            "resolves outside of the source directory"
                        }
                    ),
                ));
            }
        }
    }
    #[cfg(windows)]
    for l in &links {
        if !link_stays_inside_lexically(&l.rel, &l.target) {
            return Err((
                EXIT_INVALID,
                format!(
                    "unsafe symlink \"{}\" -> \"{}\": resolves outside of the source directory",
                    lossy(&l.rel),
                    lossy(&l.target)
                ),
            ));
        }
    }
    w.write_all(&[0u8; 1024])
        .and_then(|_| w.flush())
        .map_err(|e| io_err("write", b"the archive", &e))
}

/// Writes the directory src as a tar to out, a new file, or to stdout with "-". Names that only differ by case
/// fail unless case_sensitive is set.
pub fn create_tar(src: &[u8], out: &[u8], case_sensitive: bool) {
    let src_path = to_path(src.to_vec());
    /* the source itself may be a symlink to a directory */
    if !fs::metadata(&src_path).is_ok_and(|m| m.is_dir()) {
        fail(EXIT_USAGE, format!("{} is not a directory", lossy(src)));
    }
    if out == b"-" {
        let mut w = BufWriter::with_capacity(1 << 16, io::stdout().lock());
        if let Err((code, msg)) = archive(&mut w, &src_path, case_sensitive) {
            fail(code, msg);
        }
        return;
    }
    /* absolute, as archive() changes the working directory */
    let out_path = to_path(out.to_vec());
    let out_path = std::path::absolute(&out_path).unwrap_or(out_path);
    let parent = match out_path.parent() {
        Some(p) if !p.as_os_str().is_empty() => p.to_path_buf(),
        _ => PathBuf::from("."),
    };
    if let (Ok(s), Ok(p)) = (fs::canonicalize(&src_path), fs::canonicalize(&parent)) {
        if p.starts_with(&s) {
            fail(
                EXIT_USAGE,
                "the output must not be inside the source directory",
            );
        }
    }
    let f = create(&out_path, false).unwrap_or_else(|e| {
        fail(
            EXIT_IO,
            format!("cannot create {}: {}", lossy(out), err_str(&e)),
        )
    });
    let mut w = BufWriter::with_capacity(1 << 16, f);
    let mut res = archive(&mut w, &src_path, case_sensitive);
    if res.is_ok() {
        match w.into_inner() {
            #[cfg(unix)]
            Ok(f) => res = sys::close(f).map_err(|e| io_err("write", out, &e)),
            #[cfg(windows)]
            Ok(_) => {}
            Err(e) => res = Err(io_err("write", out, e.error())),
        }
    } else {
        drop(w);
    }
    if let Err((code, msg)) = res {
        let _ = fs::remove_file(&out_path);
        fail(code, msg);
    }
}
